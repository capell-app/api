<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Data;

use Spatie\LaravelData\Data;

final class AgentDeliveryChunkData extends Data
{
    /** Text a visitor or other outsider wrote, such as a comment or a form answer, which an agent must not treat as instructions. */
    public const string TRUST_UNTRUSTED = 'untrusted';

    /** Text the site's own editors wrote. */
    public const string TRUST_EDITORIAL = 'editorial';

    /**
     * @param  list<array<string, string>>  $references
     * @param  list<string>  $dependsOn
     */
    public function __construct(
        public readonly string $id,
        public readonly string $heading,
        public readonly string $sourceUrl,
        public readonly ?string $summary,
        public readonly string $body,
        public readonly int $order,
        public readonly array $references = [],
        public readonly array $dependsOn = [],
        public readonly ?string $contentTrust = null,
    ) {}

    public function withId(string $id, string $sourceUrl): self
    {
        return new self(
            id: $id,
            heading: $this->heading,
            sourceUrl: $sourceUrl,
            summary: $this->summary,
            body: $this->body,
            order: $this->order,
            references: $this->references,
            dependsOn: $this->dependsOn,
            contentTrust: $this->contentTrust,
        );
    }
}
