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

}
