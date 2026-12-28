<?php

namespace App\Services\Billing;

use RuntimeException;

/**
 * Operazione rifiutata da una regola della Fatturazione: il messaggio si può mostrare all'utente.
 */
class BillingException extends RuntimeException {}
