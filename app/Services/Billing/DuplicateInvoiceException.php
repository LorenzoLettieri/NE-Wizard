<?php

namespace App\Services\Billing;

/**
 * La fattura è già registrata, a mano o da un'importazione.
 */
final class DuplicateInvoiceException extends BillingException {}
