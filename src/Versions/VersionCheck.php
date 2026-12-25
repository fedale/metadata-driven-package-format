<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Versions;

use Fedale\PackageFormat\Format;

/**
 * Whether a new version's number fits what it changed against an earlier version: metadata-driven
 * compares with the version installed (whatever the instance changed meanwhile), the catalog with
 * the version published before it. The items come from ItemStates.
 *
 * - a new major version may change anything;
 * - a minor one may add items and change their settings, conditions, restrictions (added or
 *   lifted, they change who reads or writes a field), search, unique sets, a workflow's
 *   definition, a role's rights (its fields' included), but removes and renames nothing, and
 *   carries no migration steps;
 * - a patch only changes labels, layouts, forms, dashboards, translations, a workflow's description, a role's
 *   label and description, and the navigation, which is only shown: its sections, their items
 *   and order, the objects it hides, added or removed alike.
 *
 * A package whose number lies about its changes is refused: who installs a minor version
 * expects to lose nothing.
 */
final class VersionCheck
{
    /** Items that are only shown: added, removed or changed in any version. */
    private const array SHOWN_ONLY = ['translation', 'section', 'hidden'];

    /**
     * @param array<string, ItemState> $base
     * @param array<string, ItemState> $theirs
     *
     * @return list<string> what does not fit, each with its item
     */
    public static function problems(array $base, array $theirs, string $from, string $to, bool $migrates): array
    {
        [$major, $minor] = self::bump($from, $to);
        if ($major) {
            return [];
        }

        $problems = [];
        $needs = static function (string $what, ItemState $state, string $version) use (&$problems, $to): void {
            $problems[] = \sprintf('%s: %s %s: %s needs a new %s version, %s is not one.', $state->document->path, $state->kind, $state->id, $what, $version, $to);
        };
        if ($migrates) {
            $problems[] = \sprintf('%s: spec.migrations: migration steps need a new major version, %s is not one.', Format::MANIFEST, $to);
        }
        foreach ($base as $key => $state) {
            if (!isset($theirs[$key]) && !\in_array($state->kind, self::SHOWN_ONLY, true)) {
                $needs('a removal', $state, 'major');
            }
        }
        foreach ($theirs as $key => $state) {
            $old = $base[$key] ?? null;
            if (null === $old) {
                if (!$minor && !\in_array($state->kind, self::SHOWN_ONLY, true)) {
                    $needs('an addition', $state, 'minor');
                }
                continue;
            }
            if ($old->equals($state) || !\is_array($old->value) || !\is_array($state->value)) {
                continue;
            }
            $changed = array_keys(array_filter($state->value, static fn (mixed $value, int|string $key): bool => ($old->value[$key] ?? null) !== $value, \ARRAY_FILTER_USE_BOTH));
            // A workflow is called by its name: renamed, the workflows calling it break. A role is
            // held by its name: renamed, its members lose it.
            if (\in_array('name', $changed, true) && \in_array($state->kind, ['object', 'field', 'workflow', 'role'], true)) {
                $needs('a rename', $state, 'major');
            } elseif ('object' === $state->kind && \in_array('key', $changed, true)) {
                // Every table pointing at the object holds keys of its type.
                $needs('a change of key', $state, 'major');
            } elseif (!$minor && \in_array($state->kind, ['object', 'field'], true) && [] !== array_diff($changed, ['label', 'plural'])) {
                $needs(\sprintf('a change of %s', implode(', ', array_diff($changed, ['label', 'plural']))), $state, 'minor');
            } elseif (!$minor && 'workflow' === $state->kind && \in_array('definition', $changed, true)) {
                $needs('a change of definition', $state, 'minor');
            } elseif (!$minor && 'role' === $state->kind && [] !== array_diff($changed, ['label', 'description'])) {
                $needs('a change of rights', $state, 'minor');
            }
        }

        return $problems;
    }

    /**
     * @return array{bool, bool} whether the major part grew, whether the minor part did
     */
    private static function bump(string $from, string $to): array
    {
        $old = array_map(intval(...), explode('.', $from));
        $new = array_map(intval(...), explode('.', $to));

        return [$new[0] > $old[0], $new[0] === $old[0] && ($new[1] ?? 0) > ($old[1] ?? 0)];
    }
}
