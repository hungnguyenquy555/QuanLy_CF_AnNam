<?php

namespace App\Domains\Pos\Services\B05_Invoice;

use RuntimeException;

/**
 * The receipt printer could not print; the message is in Vietnamese and safe to show to the cashier.
 */
final class PrinterException extends RuntimeException {}
