<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

/**
 * What to review, as asked for: `porta review main` names a branch, a hash a
 * commit, a number a pull or merge request. Asked for nothing, the view finds
 * what there is to review itself.
 *
 * Written as `kind:value` to cross into the IDE that opens on it.
 */
final readonly class Target implements \Stringable
{
    /** The environment variable `porta review` hands the IDE its target in; read once, then removed. */
    public const string VARIABLE = 'PORTA_REVIEW_TARGET';

    public function __construct(
        public TargetKind $kind = TargetKind::Automatic,
        public string $value = '',
    ) {}

    public static function parse(string $text): ?self
    {
        $parts = \explode(':', $text, limit: 2);
        $kind = TargetKind::tryFrom($parts[0]);
        $value = $parts[1] ?? '';

        return match (true) {
            TargetKind::Automatic === $kind => new self(),
            // An option to git, or nothing at all, is no ref.
            null === $kind, '' === $value, \str_starts_with($value, '-'), TargetKind::Pull === $kind && !\ctype_digit($value) => null,
            default => new self($kind, $value),
        };
    }

    public function __toString(): string
    {
        return $this->kind->value.':'.$this->value;
    }

    /** A commit or a branch comparison: a diff between two commits, which no conversation is attached to. */
    public function isRange(): bool
    {
        return TargetKind::Commit === $this->kind || TargetKind::Branch === $this->kind;
    }
}
