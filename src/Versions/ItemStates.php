<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Versions;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\WorkflowLinks;

/**
 * A package's items, one by one, in a form that compares equal when they mean the same: the
 * installed version, the new one and what the instance holds now all go through it, and an
 * upgrade compares them item by item.
 *
 * The items: an object's own properties ("object:<id>"), each field ("field:<id>"), each view,
 * each form, each workflow, each role, each dashboard, each navigation section ("section:<id>", its position
 * included), the objects the navigation hides ("hidden:navigation"), and each translation ("translation:<locale>:<key>", its key naming objects, fields
 * and forms by id, so that a rename does not make it another item). Defaults are filled in and
 * lists that are sets are sorted: a package that leaves a default out equals one that writes it.
 */
final class ItemStates
{
    public function __construct(
        private readonly FieldTypeCatalog $fieldTypes,
    ) {
    }

    /**
     * @return array<string, ItemState> by item key
     */
    public function of(Package $package): array
    {
        // A notify's link by name (before 2.12) or by id: the same object, the same workflow.
        $package = WorkflowLinks::toIds($package);
        $names = PackageIds::of($package);
        $states = [];
        foreach ($package->documents as $document) {
            foreach (match ($document->kind) {
                DocumentKind::Object => $this->object($document),
                DocumentKind::View => [new ItemState('view', $document->id, self::view($document->spec), $document)],
                DocumentKind::Form => [new ItemState('form', $document->id, ['name' => $document->spec['name'] ?? null, 'definition' => $document->spec['definition'] ?? null], $document)],
                DocumentKind::Translations => self::translations($document, $names),
                DocumentKind::Workflow => [new ItemState('workflow', $document->id, ['name' => $document->spec['name'] ?? null, 'description' => $document->spec['description'] ?? null, 'definition' => ItemState::keySorted($document->spec['definition'] ?? null)], $document)],
                DocumentKind::Role => [new ItemState('role', $document->id, self::role($document->spec), $document)],
                DocumentKind::Navigation => self::navigation($document),
                DocumentKind::Dashboard => [new ItemState('dashboard', $document->id, ['name' => $document->spec['name'] ?? null, 'definition' => ItemState::keySorted($document->spec['definition'] ?? null)], $document)],
                default => [],
            } as $state) {
                $states[$state->key()] = $state;
            }
        }

        return $states;
    }

    /**
     * @return list<ItemState>
     */
    private function object(Document $object): array
    {
        $spec = $object->spec;
        $search = \is_array($spec['search'] ?? null) ? $spec['search'] : null;
        $states = [new ItemState('object', $object->id, [
            'name' => $spec['name'] ?? null,
            'label' => $spec['label'] ?? null,
            'plural' => $spec['plural'] ?? null,
            'icon' => $spec['icon'] ?? null,
            // Left out is a UUID key: a version written before 2.4 has the same object.
            'key' => $spec['key'] ?? 'uuid',
            'label_field' => $spec['label_field'] ?? null,
            'search' => null === $search ? null : ['handler' => $search['handler'] ?? null, 'fields' => $search['fields'] ?? null],
            // A set of sets: neither the order of the sets nor that of their fields matters.
            'unique_together' => self::sets(\is_array($spec['unique_together'] ?? null) ? $spec['unique_together'] : []),
        ], $object)];

        foreach (\is_array($spec['fields'] ?? null) ? $spec['fields'] : [] as $field) {
            if (!\is_array($field) || !\is_string($field['id'] ?? null)) {
                continue;
            }
            $type = \is_string($field['type'] ?? null) ? $field['type'] : '';
            $settings = [];
            foreach (\is_array($field['settings'] ?? null) ? $field['settings'] : [] as $key => $value) {
                $settings[(string) $key] = $value;
            }
            $settings = $this->fieldTypes->withoutDefaults($type, $settings);
            $condition = \is_array($field['condition'] ?? null) ? $field['condition'] : null;
            $states[] = new ItemState('field', $field['id'], [
                'object' => $object->id,
                'name' => $field['name'] ?? null,
                'type' => $type,
                'label' => $field['label'] ?? null,
                'required' => true === ($field['required'] ?? false),
                'unique' => true === ($field['unique'] ?? false),
                // Left out is none: a version written before 2.11 has the same field.
                'restricted' => \is_string($field['restricted'] ?? null) ? $field['restricted'] : null,
                // Its keys in one order, an option's too: what is compared part by part
                // (VersionCheck) sees no change in how storage orders them.
                'settings' => ItemState::keySorted($settings),
                'condition' => null === $condition ? null : ['field' => $condition['field'] ?? null, 'values' => $condition['values'] ?? []],
            ], $object);
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function view(array $spec): array
    {
        return [
            'object' => $spec['object'] ?? null,
            'kind' => $spec['kind'] ?? null,
            'name' => $spec['name'] ?? null,
            'default' => true === ($spec['default'] ?? false),
            'source' => \is_string($spec['source'] ?? null) ? rtrim($spec['source']) : null,
        ];
    }

    /**
     * A role's rights as sets: the order the package lists its objects, fields, actions,
     * workflows and included roles in means nothing.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function role(array $spec): array
    {
        $records = [];
        foreach (\is_array($spec['records'] ?? null) ? $spec['records'] : [] as $grant) {
            if (\is_array($grant) && \is_string($grant['object'] ?? null)) {
                $actions = array_values(array_filter(\is_array($grant['actions'] ?? null) ? $grant['actions'] : [], is_string(...)));
                sort($actions);
                $records[$grant['object']] = $actions;
            }
        }
        ksort($records);
        $fields = [];
        foreach (\is_array($spec['fields'] ?? null) ? $spec['fields'] : [] as $grant) {
            if (\is_array($grant) && \is_string($grant['field'] ?? null)) {
                $actions = array_values(array_filter(\is_array($grant['actions'] ?? null) ? $grant['actions'] : [], is_string(...)));
                sort($actions);
                $fields[$grant['field']] = $actions;
            }
        }
        ksort($fields);

        return [
            'name' => $spec['name'] ?? null,
            'label' => $spec['label'] ?? null,
            'description' => $spec['description'] ?? null,
            'records' => $records,
            'fields' => $fields,
            'workflows' => self::set($spec['workflows'] ?? null),
            'includes' => self::set($spec['includes'] ?? null),
        ];
    }

    /**
     * Each section an item of its own, matched by its id so that a renamed one is the same; the
     * order of the sections and of their items matters (it is the home page's).
     *
     * @return list<ItemState>
     */
    private static function navigation(Document $document): array
    {
        $states = [];
        foreach (\is_array($document->spec['sections'] ?? null) ? $document->spec['sections'] : [] as $position => $section) {
            if (!\is_array($section) || !\is_string($section['id'] ?? null)) {
                continue;
            }
            $states[] = new ItemState('section', $section['id'], [
                'name' => $section['name'] ?? null,
                'label' => $section['label'] ?? null,
                'position' => $position,
                'items' => array_values(\is_array($section['items'] ?? null) ? $section['items'] : []),
            ], $document);
        }
        $states[] = new ItemState('hidden', 'navigation', self::set($document->spec['hidden'] ?? null), $document);

        return $states;
    }

    /**
     * @return list<string>
     */
    private static function set(mixed $values): array
    {
        $set = array_values(array_filter(\is_array($values) ? $values : [], is_string(...)));
        sort($set);

        return $set;
    }

    /**
     * @return list<ItemState>
     */
    private static function translations(Document $document, PackageIds $names): array
    {
        $locale = \is_string($document->spec['locale'] ?? null) ? $document->spec['locale'] : '';
        $states = [];
        foreach (\is_array($document->spec['entries'] ?? null) ? $document->spec['entries'] : [] as $key => $text) {
            $states[] = new ItemState('translation', $locale.':'.$names->translationKey((string) $key), $text, $document, ['locale' => $locale, 'key' => (string) $key]);
        }

        return $states;
    }

    /**
     * @param array<mixed> $sets
     *
     * @return list<list<string>>
     */
    private static function sets(array $sets): array
    {
        $sorted = [];
        foreach ($sets as $set) {
            $set = array_values(array_filter(\is_array($set) ? $set : [], is_string(...)));
            sort($set);
            $sorted[] = $set;
        }
        usort($sorted, static fn (array $a, array $b): int => implode(',', $a) <=> implode(',', $b));

        return $sorted;
    }
}
