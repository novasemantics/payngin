<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Data;

use Illuminate\Contracts\Support\Responsable;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Novasemantics\Payngin\Enums\InitiationType;
use Symfony\Component\HttpFoundation\Response;

final readonly class Initiation implements JsonSerializable, Responsable
{
    /**
     * @param  array<string, string>  $fields
     */
    private function __construct(
        public InitiationType $type,
        public string $reference,
        public ?string $gatewayReference = null,
        public ?string $url = null,
        public array $fields = [],
    ) {
        if ($type === InitiationType::Redirect && ($url === null || $url === '')) {
            throw new InvalidArgumentException('A redirect initiation requires a target URL.');
        }

        if ($type === InitiationType::FormPost && ($url === null || $url === '' || $fields === [])) {
            throw new InvalidArgumentException('A form-post initiation requires a target URL and fields.');
        }
    }

    public static function redirect(string $url, string $reference, ?string $gatewayReference = null): self
    {
        return new self(
            type: InitiationType::Redirect,
            reference: $reference,
            gatewayReference: $gatewayReference,
            url: $url,
        );
    }

    /**
     * @param  array<string, string>  $fields
     */
    public static function formPost(string $url, array $fields, string $reference): self
    {
        return new self(
            type: InitiationType::FormPost,
            reference: $reference,
            url: $url,
            fields: $fields,
        );
    }

    public function lookupReference(): string
    {
        return $this->gatewayReference ?? $this->reference;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => $this->type->value,
            'reference' => $this->reference,
        ];

        if ($this->gatewayReference !== null) {
            $data['gateway_reference'] = $this->gatewayReference;
        }

        $data['url'] = $this->url;

        if ($this->fields !== []) {
            $data['fields'] = $this->fields;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toResponse($request): Response
    {
        if ($request->expectsJson()) {
            return response()->json($this->toArray());
        }

        return match ($this->type) {
            InitiationType::Redirect => redirect()->away($this->url ?? throw new LogicException('Redirect initiation is missing a URL.')),
            InitiationType::FormPost => response()->view('payngin::form-post', [
                'url' => $this->url,
                'fields' => $this->fields,
            ]),
        };
    }
}
