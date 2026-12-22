<?php

namespace App\Domain\Ledger;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class LedgerConflict extends ConflictHttpException {}
