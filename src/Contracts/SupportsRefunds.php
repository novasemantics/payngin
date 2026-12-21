<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Contracts;

use Novasemantics\Payngin\Data\RefundRequest;
use Novasemantics\Payngin\Data\RefundResult;

interface SupportsRefunds
{
    public function refund(string $transactionId, RefundRequest $request): RefundResult;
}
