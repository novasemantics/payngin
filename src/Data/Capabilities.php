<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use Novasemantics\Payngin\Support\Capability;

final readonly class Capabilities
{
    public function __construct(
        public bool $refunds = false,
        public bool $partialRefunds = false,
        public bool $statusLookup = true,
    ) {}

    public function supports(string $capability): bool
    {
        return match ($capability) {
            Capability::REFUNDS => $this->refunds,
            Capability::PARTIAL_REFUNDS => $this->partialRefunds,
            Capability::STATUS_LOOKUP => $this->statusLookup,
            default => false,
        };
    }

    /**
     * @return array{refunds: bool, partial_refunds: bool, status_lookup: bool}
     */
    public function toArray(): array
    {
        return [
            'refunds' => $this->refunds,
            'partial_refunds' => $this->partialRefunds,
            'status_lookup' => $this->statusLookup,
        ];
    }
}
