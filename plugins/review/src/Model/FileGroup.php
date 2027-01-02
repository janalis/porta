<?php

declare(strict_types=1);

namespace Porta\ReviewPlugin\Model;

/**
 * What a changed file is to a reviewer: the code that ships, the tests that
 * hold it, or everything around them. Declared in reading order — production
 * first — which is the order the review lists and shows its files in.
 */
enum FileGroup: int
{
    case Production = 0;
    case Tests = 1;
    case Other = 2;

    /** Extensions of files that are code somewhere; the rest is documentation, data, configuration. */
    private const array CODE = [
        'php',
        'phtml',
        'rhp',
        'rade',
        'inc',
        'twig',
        'js',
        'jsx',
        'mjs',
        'cjs',
        'ts',
        'tsx',
        'mts',
        'cts',
        'vue',
        'svelte',
        'css',
        'scss',
        'sass',
        'less',
        'html',
        'htm',
        'py',
        'rb',
        'go',
        'rs',
        'java',
        'kt',
        'kts',
        'scala',
        'swift',
        'c',
        'h',
        'cc',
        'cpp',
        'hpp',
        'cs',
        'm',
        'sh',
        'bash',
        'zsh',
        'pl',
        'lua',
        'sql',
        'graphql',
        'proto',
        'ex',
        'exs',
        'erl',
        'hs',
        'ml',
        'dart',
        'r',
    ];

    public static function of(string $path): self
    {
        return match (true) {
            1 === \preg_match('#(^|/)(tests?|specs?|__tests__|fixtures)/#i', $path), 1 === \preg_match('#(Test|Spec|TestCase|[._-]test|[._-]spec|\.feature)(\.\w+)?$#', $path) => self::Tests,
            \in_array(\strtolower(\pathinfo($path, \PATHINFO_EXTENSION)), self::CODE, strict: true) => self::Production,
            default => self::Other,
        };
    }
}
