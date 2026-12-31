<?php

namespace App\Services;

use RuntimeException;

/** Bentrok Idempotency-Key POS: kunci sama dipakai ulang dengan isi transaksi berbeda (HTTP 409). */
class PosConflictException extends RuntimeException
{
}
