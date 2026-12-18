<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

/** Unveränderlicher Zustand einer Artikelfassung. contentHash = Hash des deterministischen Manifests aus Text und Medien. */
final class Version
{
    /** @param list<string> $contributors OIDs aller, die diese Fassung erstellt oder geändert haben */
    public function __construct(
        public readonly Status $status,
        public readonly string $contentHash,
        public readonly array $contributors,
        public readonly ?string $approvedHash = null,
        public readonly ?string $approvedBy = null,
    ) {
    }

    public function with(Status $status, ?string $contentHash = null, ?array $contributors = null, ?string $approvedHash = null, ?string $approvedBy = null): self
    {
        return new self($status, $contentHash ?? $this->contentHash, $contributors ?? $this->contributors, $approvedHash, $approvedBy);
    }
}
