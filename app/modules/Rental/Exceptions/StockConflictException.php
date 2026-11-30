<?php

namespace Modules\Rental\Exceptions;

use RuntimeException;

class StockConflictException extends RuntimeException
{
    /**
     * @param  array<int, array{diminta: int, tersedia: int}>  $kekurangan
     */
    public function __construct(public readonly array $kekurangan, ?string $message = null)
    {
        parent::__construct($message ?? 'Stok peralatan tidak mencukupi pada rentang tanggal yang dipilih.');
    }
}
