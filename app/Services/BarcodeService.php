<?php

namespace App\Services;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class BarcodeService
{
    /**
     * Genera un PLU numérico de 5 dígitos secuencial.
     */
    public function generateUniqueInternalCode(): string
    {
        if (DB::getDriverName() === 'sqlite') {
            // Fallback para SQLite en entorno de testing (evita REGEXP y CAST AS UNSIGNED)
            $lastCode = Product::withTrashed()
                ->lockForUpdate()
                ->get(['internal_code'])
                ->filter(fn ($p) => ctype_digit((string) $p->internal_code) && strlen((string) $p->internal_code) <= 5)
                ->max(fn ($p) => (int) $p->internal_code);
            $nextNumber = $lastCode ? $lastCode + 1 : 1;
        } else {
            // Obtener el último código interno numérico de hasta 5 dígitos (incluso si fue borrado)
            $lastCode = Product::withTrashed()
                ->lockForUpdate()
                ->whereRaw('internal_code REGEXP "^[0-9]{1,5}$"')
                ->orderByRaw('CAST(internal_code AS UNSIGNED) DESC')
                ->first();
            $nextNumber = $lastCode ? (int) $lastCode->internal_code + 1 : 1;
        }

        // Si por alguna razón el número ya existe, buscamos el siguiente disponible
        while (Product::withTrashed()->where('internal_code', str_pad($nextNumber, 5, '0', STR_PAD_LEFT))->exists()) {
            $nextNumber++;
        }

        return str_pad($nextNumber, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Genera un EAN-13 de uso interno estandarizado (13 dígitos estrictamente numéricos).
     * Formato: Prefijo (20) + Relleno (00000) + PLU numérico (5 dígitos) + Checksum (1 dígito).
     * Si el código interno contiene letras o guiones (ej. 'HW302', 'SEC-B01'), deriva
     * un identificador numérico determinístico de 5 dígitos (10000..99998) sin letras,
     * y ante colisión en `products.barcode` (incluyendo soft-deleted) avanza el offset numérico.
     */
    public function generateInternalEan13(string $plu): string
    {
        $trimmed = trim($plu);
        if ($trimmed !== '' && ctype_digit($trimmed) && strlen($trimmed) <= 5) {
            $seedNumber = (int) $trimmed;
        } elseif ($trimmed !== '' && ctype_digit($trimmed)) {
            $seedNumber = (int) substr($trimmed, -5);
        } else {
            $seedNumber = (abs(crc32(strtoupper($trimmed))) % 89999) + 10000;
        }

        $firstCandidate = $this->buildEan13FromFiveDigits($seedNumber);
        if (! $this->barcodeExistsInDatabase($firstCandidate)) {
            return $firstCandidate;
        }

        for ($offset = 1; $offset < 100000; $offset++) {
            $candidateNumber = ($seedNumber + $offset) % 100000;
            if ($candidateNumber === 0) {
                continue;
            }
            $candidateEan = $this->buildEan13FromFiveDigits($candidateNumber);
            if (! $this->barcodeExistsInDatabase($candidateEan)) {
                return $candidateEan;
            }
        }

        return $firstCandidate;
    }

    private function buildEan13FromFiveDigits(int $fiveDigitNum): string
    {
        $numericPlu = str_pad((string) ($fiveDigitNum % 100000), 5, '0', STR_PAD_LEFT);
        $base = '2000000'.$numericPlu;

        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $digit = (int) $base[$i];
            // Peso 1 para posiciones impares (idx par), Peso 3 para posiciones pares (idx impar)
            $sum += ($i % 2 === 0) ? $digit : $digit * 3;
        }
        $checksum = (10 - ($sum % 10)) % 10;

        return $base.$checksum;
    }

    private function barcodeExistsInDatabase(string $barcode): bool
    {
        try {
            if (! SchemaSafeSoftDeletes::hasColumn('products', 'barcode')) {
                return false;
            }

            return DB::table('products')->where('barcode', $barcode)->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
