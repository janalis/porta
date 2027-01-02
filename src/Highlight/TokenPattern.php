<?php

declare(strict_types=1);

namespace Porta\Highlight;

use Tempest\Highlight\IsPattern;
use Tempest\Highlight\Pattern;
use Tempest\Highlight\Tokens\TokenType;

/**
 * A regex/token-type pair, for the house grammars whose every rule is one flat
 * pattern with no behaviour of its own ({@see Json\JsonPatterns},
 * {@see Rhp\RhpLanguage}): they declare their rules inline rather than as a
 * class apiece.
 */
final readonly class TokenPattern implements Pattern
{
    use IsPattern;

    public function __construct(
        private string $pattern,
        private TokenType $tokenType,
    ) {}

    public function getPattern(): string
    {
        return $this->pattern;
    }

    #[\Override]
    public function getTokenType(): TokenType
    {
        return $this->tokenType;
    }
}
