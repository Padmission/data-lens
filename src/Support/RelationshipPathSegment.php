<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

/**
 * Encodes/decodes Data Lens relationship paths.
 *
 * A path is a dot-delimited sequence of segments. Each segment is either
 * a plain relation name ("users") or a relation@MorphTargetFQCN pair
 * ("payeeable@App\Models\Agency"). The @ sigil is private to Data Lens —
 * users never see it.
 *
 * Path examples:
 *   "users"                                       — single BelongsTo segment
 *   "users.profile"                               — nested BelongsTo
 *   "payeeable@App\Models\Agency"                 — MorphTo with branch
 *   "payeeable@App\Models\Agency.country.name"    — MorphTo branch then nested
 */
class RelationshipPathSegment
{
    public const SIGIL = '@';

    /**
     * Encode a (relation, morphTarget) pair into a single segment.
     */
    public static function encodeSegment(string $relation, ?string $morphTarget): string
    {
        return $morphTarget !== null && $morphTarget !== ''
            ? $relation . self::SIGIL . $morphTarget
            : $relation;
    }

    /**
     * Decode a single segment into (relation, morphTarget|null).
     * The summary form stores a target in its table column name form, with "__" for each backslash.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function decodeSegment(string $segment): array
    {
        $pos = strpos($segment, self::SIGIL);

        if ($pos === false) {
            return [$segment, null];
        }

        $relation = substr($segment, 0, $pos);
        $morphTarget = str_replace('__', '\\', substr($segment, $pos + 1));

        return [$relation, $morphTarget === '' ? null : $morphTarget];
    }

    /**
     * Return the bare relation name from a (possibly encoded) segment.
     */
    public static function relation(string $segment): string
    {
        [$relation] = self::decodeSegment($segment);

        return $relation;
    }

    /**
     * Return the morph target FQCN from a segment, or null if not a morph segment.
     */
    public static function morphTarget(string $segment): ?string
    {
        [, $morphTarget] = self::decodeSegment($segment);

        return $morphTarget;
    }

    /**
     * Split a relationship path on "." and return raw (possibly-encoded) segments.
     *
     * @return array<int, string>
     */
    public static function segments(?string $path): array
    {
        if ($path === null || $path === '') {
            return [];
        }

        return explode('.', $path);
    }

    /**
     * Split a relationship path and decode each segment into (relation, morphTarget|null) pairs.
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    public static function decodedPath(?string $path): array
    {
        return array_map(
            self::decodeSegment(...),
            self::segments($path),
        );
    }

    /**
     * Strip morph-target encoding from every segment, returning a plain relation-only dotted path.
     * Useful for codepaths that still operate on bare relation names.
     */
    public static function relationOnlyPath(?string $path): string
    {
        if ($path === null || $path === '') {
            return '';
        }

        return implode('.', array_map(
            self::relation(...),
            self::segments($path),
        ));
    }

    /**
     * The whole path in words: "customer → company".
     */
    public static function describe(?string $path): string
    {
        return implode(' → ', array_map(self::describeSegment(...), self::segments($path)));
    }

    /**
     * The first level with a count of the levels after it: "customer (+1)".
     */
    public static function shortLabel(?string $path): string
    {
        $segments = self::segments($path);

        if ($segments === []) {
            return '';
        }

        $label = self::describeSegment($segments[0]);
        $additionalLevels = count($segments) - 1;

        return $additionalLevels === 0 ? $label : "{$label} (+{$additionalLevels})";
    }

    private static function describeSegment(string $segment): string
    {
        [$relation, $morphTarget] = self::decodeSegment($segment);

        return $morphTarget === null ? $relation : $relation . ' → ' . class_basename($morphTarget);
    }

    /**
     * Decode a column config's "relationship" key into per-level form fields.
     * Returns the column with first/second/third_level_relationship and
     * matching morph_target keys populated based on the encoded path.
     */
    public static function decodeColumnRelationship(array $column): array
    {
        $relationship = $column['relationship'] ?? null;

        if (! is_string($relationship) || $relationship === '') {
            return $column;
        }

        $segments = self::decodedPath($relationship);
        $levelKeys = [
            ['first_level_relationship', 'first_level_morph_target'],
            ['second_level_relationship', 'second_level_morph_target'],
            ['third_level_relationship', 'third_level_morph_target'],
        ];

        foreach ($segments as $index => [$relation, $morphTarget]) {
            if (! isset($levelKeys[$index])) {
                break;
            }

            [$relationKey, $morphKey] = $levelKeys[$index];
            $column[$relationKey] = $relation;
            $column[$morphKey] = $morphTarget;
        }

        return $column;
    }
}
