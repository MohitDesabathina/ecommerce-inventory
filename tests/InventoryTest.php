<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
require_once __DIR__.'/../src/Inventory.php';

final class InventoryTest extends TestCase
{
    private string $path;
    private Inventory $store;

    protected function setUp(): void
    {
        $this->path='.runtime/unit-'.bin2hex(random_bytes(8)).'/db.sqlite';
        $this->store=new Inventory($this->path);
    }

    public function testBoundariesAndDestinations(): void
    {
        $rows=$this->store->stock('00003104',true,1);
        self::assertCount(1,$rows);
        self::assertSame(3,$rows[0]['available']);
        self::assertSame(['WEST'],$rows[0]['destinations']);
        self::assertSame([],$this->store->stock('3104'));
        self::assertSame([],$this->store->stock("FL-01' OR 1=1 --"));
    }

    public function testPageLookaheadAndOrdering(): void
    {
        $db=new PDO('sqlite:'.$this->path);
        $db->beginTransaction();
        for ($i=0;$i<94;$i++) {
            $db->prepare("INSERT INTO product VALUES (?,?,?)")->execute(["Z-$i","0000$i","Sample $i"]);
            $db->prepare("INSERT INTO stock VALUES (?,'EAST',2,0,2)")->execute(["Z-$i"]);
        }
        $db->commit();
        $rows=[];
        foreach ([1=>51,2=>51,3=>2] as $page=>$expected) {
            $result=$this->store->stock('',false,$page);
            self::assertCount($expected,$result);
            array_push($rows,...array_slice($result,0,50));
        }
        $keys=static fn(array $row)=>[$row['sku'],$row['warehouse']];
        self::assertSame(array_map($keys,$this->store->stock()),array_map($keys,$rows));
    }

}
