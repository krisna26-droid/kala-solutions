<?php

declare(strict_types=1);

namespace App\Services\Finance;

/** An invoice action that the invoice's or folio's state does not allow (C4.4). */
class InvoiceStateException extends \RuntimeException
{
}
