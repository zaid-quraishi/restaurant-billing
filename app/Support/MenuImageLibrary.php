<?php

namespace App\Support;

// Matches a menu item name to a bundled stock photo in public/lib, using
// simple token-overlap scoring against public/lib/index.json.
class MenuImageLibrary
{
    protected const STOPWORDS = ['with', 'and', 'the', 'of', 'a', 'in', 'on', 'style', 'recipe', 'dish'];

    // The library index carries no veg/non-veg metadata, so we infer it from
    // an entry's own tokens (the same words used for matching). A wrong photo
    // is worse than no photo, so any hit on these blocks the match outright.
    protected const NON_VEG_TOKENS = [
        'chicken', 'mutton', 'lamb', 'beef', 'pork', 'bacon', 'ham', 'sausage',
        'fish', 'prawn', 'shrimp', 'crab', 'lobster', 'squid', 'oyster', 'anchovy',
        'salmon', 'tuna', 'seafood', 'egg', 'eggs', 'meat', 'turkey', 'duck', 'goat',
    ];

    protected const VEG_TOKENS = ['veg', 'vegetarian', 'vegan', 'paneer', 'tofu'];

    protected static ?array $index = null;

    // Returns a path like "lib/chicken-tikka-masala.jpg" (relative, suitable
    // for image_path / asset()), or null if no library entry matches strongly
    // enough, or the best candidate's inferred veg status conflicts with the item's.
    public static function match(string $name, bool $isVeg): ?string
    {
        $index = static::loadIndex();
        if (empty($index)) {
            return null;
        }

        $nameTokens = static::tokenize($name);
        if (empty($nameTokens)) {
            return null;
        }

        $best = null;
        $bestScore = 0;
        $bestTokenCount = PHP_INT_MAX;

        foreach ($index as $entry) {
            $entryTokens = $entry['tokens'] ?? [];
            $score = count(array_intersect($nameTokens, $entryTokens));

            // Require a real match, not a single generic word: either 2+ shared
            // tokens, or 1 token that covers more than half the item's name
            // (so a single-word dish like "Alfajores" can still match on 1).
            $strongEnough = $score >= 2 || ($score >= 1 && $score / count($nameTokens) > 0.5);
            if (! $strongEnough) {
                continue;
            }

            // Never hand a veg item a non-veg-looking photo, or vice versa.
            $entryIsNonVeg = (bool) array_intersect($entryTokens, static::NON_VEG_TOKENS);
            $entryIsVeg = (bool) array_intersect($entryTokens, static::VEG_TOKENS);
            if ($isVeg && $entryIsNonVeg) {
                continue;
            }
            if (! $isVeg && $entryIsVeg) {
                continue;
            }

            $tokenCount = count($entryTokens);
            if ($score > $bestScore || ($score === $bestScore && $tokenCount < $bestTokenCount)) {
                $best = $entry;
                $bestScore = $score;
                $bestTokenCount = $tokenCount;
            }
        }

        if (! $best || $bestScore < 1) {
            return null;
        }

        return 'lib/'.$best['file'];
    }

    protected static function loadIndex(): array
    {
        if (static::$index !== null) {
            return static::$index;
        }

        $path = public_path('lib/index.json');
        if (! file_exists($path)) {
            return static::$index = [];
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return static::$index = [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return static::$index = [];
        }

        return static::$index = $decoded;
    }

    protected static function tokenize(string $text): array
    {
        $lower = strtolower($text);
        $parts = preg_split('/[^a-z0-9]+/', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($parts, function (string $token) {
            return strlen($token) >= 2 && ! in_array($token, static::STOPWORDS, true);
        }));
    }
}
