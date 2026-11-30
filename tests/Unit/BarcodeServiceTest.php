<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\BarcodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarcodeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_internal_ean13_is_deterministic_and_valid_when_free(): void
    {
        $service = new BarcodeService;

        $eanNumeric = $service->generateInternalEan13('15');
        $this->assertSame('2000000000152', $eanNumeric);
        $this->assertSame($eanNumeric, $service->generateInternalEan13('00015'));
        $this->assertTrue($this->isValidEan13Checksum($eanNumeric));

        $eanAlpha = $service->generateInternalEan13('HW302');
        $this->assertMatchesRegularExpression('/^2000000\d{6}$/', $eanAlpha);
        $this->assertSame($eanAlpha, $service->generateInternalEan13('hw302'));
        $this->assertTrue($this->isValidEan13Checksum($eanAlpha));
    }

    public function test_generate_internal_ean13_advances_offset_on_active_and_soft_deleted_barcode_collisions(): void
    {
        $service = new BarcodeService;

        // 1. Colisión numérica ('00005' -> semilla 5 -> 2000000000055): ocupamos semilla 5 (activo) y 6 (soft-deleted)
        $eanSeed5 = $service->generateInternalEan13('00005');
        $eanSeed6 = $service->generateInternalEan13('00006');
        $eanSeed7 = $service->generateInternalEan13('00007');

        Product::create([
            'name' => 'Producto Activo Ocupando Semilla 5',
            'internal_code' => 'ACT-005',
            'barcode' => $eanSeed5,
            'cost_price' => 1000,
            'selling_price' => 1500,
            'stock' => 5,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $trashedProd = Product::create([
            'name' => 'Producto En Papelera Ocupando Semilla 6',
            'internal_code' => 'DEL-006',
            'barcode' => $eanSeed6,
            'cost_price' => 1000,
            'selling_price' => 1500,
            'stock' => 0,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);
        $trashedProd->delete();
        $this->assertSoftDeleted('products', ['id' => $trashedProd->id]);

        // Al pedir EAN para '00005', salta 00005 (activo) y 00006 (en papelera) y devuelve exactamente el de 00007
        $resolvedNumeric = $service->generateInternalEan13('00005');
        $this->assertSame($eanSeed7, $resolvedNumeric);
        $this->assertTrue($this->isValidEan13Checksum($resolvedNumeric));

        // 2. Colisión de hash CRC32 en código alfanumérico ('HW302')
        $baseAlphaEan = $service->generateInternalEan13('HW302');
        $baseFiveDigits = (int) substr($baseAlphaEan, 7, 5);

        Product::create([
            'name' => 'Producto Ocupando Hash HW302',
            'internal_code' => 'OTHER-HASH',
            'barcode' => $baseAlphaEan,
            'cost_price' => 2000,
            'selling_price' => 3000,
            'stock' => 3,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $resolvedAlphaEan = $service->generateInternalEan13('HW302');
        $this->assertNotSame($baseAlphaEan, $resolvedAlphaEan);
        $this->assertMatchesRegularExpression('/^2000000\d{6}$/', $resolvedAlphaEan);
        $this->assertTrue($this->isValidEan13Checksum($resolvedAlphaEan));

        $expectedNextFive = ($baseFiveDigits + 1) % 100000;
        if ($expectedNextFive === 0) {
            $expectedNextFive = 1;
        }
        $this->assertSame(
            str_pad((string) $expectedNextFive, 5, '0', STR_PAD_LEFT),
            substr($resolvedAlphaEan, 7, 5)
        );
    }

    private function isValidEan13Checksum(string $ean): bool
    {
        if (! preg_match('/^\d{13}$/', $ean)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $d = (int) $ean[$i];
            $sum += ($i % 2 === 0) ? $d : $d * 3;
        }
        $expected = (10 - ($sum % 10)) % 10;

        return ((int) $ean[12]) === $expected;
    }
}
