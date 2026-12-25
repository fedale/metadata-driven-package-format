<?php

declare(strict_types=1);

namespace Fedale\PackageFormat;

/**
 * The ids and names of a package's documents, for resolving references; built from documents
 * that passed their schema. Duplicates are reported as problems.
 *
 * With the indexes of the packages the package requires (withRequired()), objects and fields
 * resolve in those too: a requiring package references their items. hasOwnObject() and
 * isOwnField() tell its own items apart.
 *
 * @internal used by PackageChecker
 */
final class PackageIndex
{
    /** @var list<Problem> */
    public readonly array $problems;

    /** @var array<string, true> object ids */
    private array $objects = [];

    /** @var array<string, string> field id => the id of its object */
    private array $fieldOwners = [];

    /** @var array<string, array<string, array<mixed>>> object id => field name => field */
    private array $fields = [];

    /** @var array<string, self> the indexes of the required packages, by package name */
    private array $required = [];

    /** @var list<string> the form ids */
    private array $forms = [];

    /** @var array<string, bool> workflow id => whether it is manual (a role may run it) */
    private array $workflows = [];

    /** @var array<string, list<string>> role id => the ids of the roles it includes */
    private array $roles = [];

    /** @var list<string> the dashboard ids */
    private array $dashboards = [];

    /** @var array<string, string> view id => its kind (form, grid) */
    private array $views = [];

    /**
     * @param list<Document> $documents
     */
    public function __construct(array $documents)
    {
        $problems = [];
        $ids = [];
        $names = [];
        foreach ($documents as $document) {
            // Ids are unique per kind: an object and a form may share one.
            $key = $document->kind->value.' '.$document->id;
            if (isset($ids[$key])) {
                $problems[] = new Problem($document->path, 'id', new Text('id_twice', 'Already the id of %document%.', ['document' => $ids[$key]]));
            }
            $ids[$key] ??= $document->path;

            $unique = self::uniqueName($document);
            if (null !== $unique) {
                [$name, $at] = $unique;
                if (isset($names[$name])) {
                    $problems[] = new Problem($document->path, $at, new Text('name_twice', 'Same as in %document%.', ['document' => $names[$name]]));
                }
                $names[$name] ??= $document->path;
            }

            if (DocumentKind::Form === $document->kind) {
                $this->forms[] = $document->id;
            }
            if (DocumentKind::Dashboard === $document->kind) {
                $this->dashboards[] = $document->id;
            }
            if (DocumentKind::Workflow === $document->kind) {
                $definition = \is_array($document->spec['definition'] ?? null) ? $document->spec['definition'] : [];
                $trigger = \is_array($definition['trigger'] ?? null) ? $definition['trigger'] : [];
                $this->workflows[$document->id] = 'manual' === ($trigger['on'] ?? null);
            }
            if (DocumentKind::Role === $document->kind) {
                $this->roles[$document->id] = array_values(array_filter(\is_array($document->spec['includes'] ?? null) ? $document->spec['includes'] : [], \is_string(...)));
            }
            if (DocumentKind::View === $document->kind) {
                $this->views[$document->id] = \is_string($document->spec['kind'] ?? null) ? $document->spec['kind'] : '';
            }
            if (DocumentKind::Object === $document->kind) {
                $this->objects[$document->id] = true;
                $problems = [...$problems, ...$this->indexFields($document)];
            }
        }
        $this->problems = $problems;
    }

    /**
     * @param array<string, self> $required the indexes of the required packages, by name
     */
    public function withRequired(array $required): void
    {
        $this->required = $required;
    }

    /**
     * Whether the id names an object of the package or of a package it requires.
     */
    public function hasObject(string $id): bool
    {
        return $this->hasOwnObject($id) || null !== $this->requiredPackageOf($id);
    }

    public function hasOwnObject(string $id): bool
    {
        return isset($this->objects[$id]);
    }

    /**
     * The required package defining the object; null for an object of the package, or none.
     */
    public function requiredPackageOf(string $objectId): ?string
    {
        foreach ($this->required as $name => $index) {
            if ($index->hasOwnObject($objectId)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Whether the id names a workflow of the package or of a package it requires: one a
     * run_workflow step may call.
     */
    public function hasWorkflow(string $id): bool
    {
        if (isset($this->workflows[$id])) {
            return true;
        }
        foreach ($this->required as $index) {
            if ($index->hasWorkflow($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the id names a manual workflow of the package or of a package it requires: one a
     * role may run (a run permission exists for manual workflows only).
     */
    public function isManualWorkflow(string $id): bool
    {
        if (isset($this->workflows[$id])) {
            return $this->workflows[$id];
        }
        foreach ($this->required as $index) {
            if ($index->hasWorkflow($id)) {
                return $index->isManualWorkflow($id);
            }
        }

        return false;
    }

    /**
     * Whether the id names a role of the package or of a package it requires.
     */
    public function hasRole(string $id): bool
    {
        return isset($this->roles[$id]) || array_any($this->required, static fn (self $index): bool => $index->hasRole($id));
    }

    /**
     * The package's own roles, each with the ids of the roles it includes.
     *
     * @return array<string, list<string>>
     */
    public function ownRoles(): array
    {
        return $this->roles;
    }

    /**
     * Whether the id names a form of the package or of a package it requires.
     */
    public function hasForm(string $id): bool
    {
        return \in_array($id, $this->forms, true) || array_any($this->required, static fn (self $index): bool => $index->hasForm($id));
    }

    /**
     * Whether the id names a dashboard of the package or of a package it requires.
     */
    public function hasDashboard(string $id): bool
    {
        return \in_array($id, $this->dashboards, true) || array_any($this->required, static fn (self $index): bool => $index->hasDashboard($id));
    }

    /**
     * The kind of a view of the package or of a package it requires (form, grid); null for none.
     */
    public function viewKind(string $id): ?string
    {
        if (isset($this->views[$id])) {
            return $this->views[$id];
        }
        foreach ($this->required as $index) {
            if (null !== ($kind = $index->viewKind($id))) {
                return $kind;
            }
        }

        return null;
    }

    public function ownerOf(string $fieldId): ?string
    {
        if (isset($this->fieldOwners[$fieldId])) {
            return $this->fieldOwners[$fieldId];
        }
        foreach ($this->required as $index) {
            if (null !== ($owner = $index->ownerOf($fieldId))) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * A field of the package or of a package it requires, as its document writes it; null for
     * none.
     *
     * @return array<mixed>|null
     */
    public function field(string $fieldId): ?array
    {
        $owner = $this->ownerOf($fieldId);
        if (null === $owner) {
            return null;
        }
        foreach ($this->fieldsOf($owner) as $field) {
            if (($field['id'] ?? null) === $fieldId) {
                return $field;
            }
        }

        return null;
    }

    public function isOwnField(string $fieldId): bool
    {
        return isset($this->fieldOwners[$fieldId]);
    }

    /**
     * @return array<string, array<mixed>> the fields of an object, by name
     */
    public function fieldsOf(string $objectId): array
    {
        if (isset($this->fields[$objectId])) {
            return $this->fields[$objectId];
        }
        foreach ($this->required as $index) {
            if ($index->hasOwnObject($objectId)) {
                return $index->fieldsOf($objectId);
            }
        }

        return [];
    }

    /**
     * The package's own ids, by kind: objects, fields, forms, workflows, roles, dashboards.
     *
     * @return array{objects: list<string>, fields: list<string>, forms: list<string>, workflows: list<string>, roles: list<string>, dashboards: list<string>}
     */
    public function ownIds(): array
    {
        return ['objects' => array_keys($this->objects), 'fields' => array_keys($this->fieldOwners), 'forms' => $this->forms, 'workflows' => array_keys($this->workflows), 'roles' => array_keys($this->roles), 'dashboards' => $this->dashboards];
    }

    /**
     * @return list<Problem>
     */
    private function indexFields(Document $object): array
    {
        $problems = [];
        $names = [];
        /** @var list<array<string, mixed>> $fields the schema guarantees a list of maps */
        $fields = $object->spec['fields'];
        foreach ($fields as $position => $field) {
            $id = \is_string($field['id']) ? $field['id'] : '';
            $name = \is_string($field['name']) ? $field['name'] : '';
            // Field ids are unique across the package: references name a field by its id alone.
            if (isset($this->fieldOwners[$id])) {
                $problems[] = new Problem($object->path, \sprintf('spec.fields.%d.id', $position), new Text('field_id_twice', 'Already the id of a field of "%object%".', ['object' => $this->fieldOwners[$id]]));
            }
            if (isset($names[$name])) {
                $problems[] = new Problem($object->path, \sprintf('spec.fields.%d.name', $position), new Text('field_name_twice', 'Another field of the object has this name.'));
            }
            $this->fieldOwners[$id] ??= $object->id;
            $this->fields[$object->id][$name] ??= $field;
            $names[$name] = true;
        }

        return $problems;
    }

    /**
     * What must be unique in a package beyond ids: object, form, workflow, role and dashboard names, a view's
     * name per object and kind, one Translations document per language, one Seed per object, one
     * Navigation document.
     *
     * @return array{string, string}|null the unique key, and where the document holds it
     */
    private static function uniqueName(Document $document): ?array
    {
        $spec = $document->spec;

        return match ($document->kind) {
            DocumentKind::Object, DocumentKind::Form, DocumentKind::Workflow, DocumentKind::Role, DocumentKind::Dashboard => \is_string($spec['name'] ?? null) ? [$document->kind->value.' '.$spec['name'], 'spec.name'] : null,
            DocumentKind::View => \is_string($spec['object'] ?? null) && \is_string($spec['kind'] ?? null) && \is_string($spec['name'] ?? null)
                ? [\sprintf('View %s %s %s', $spec['object'], $spec['kind'], $spec['name']), 'spec.name']
                : null,
            DocumentKind::Translations => \is_string($spec['locale'] ?? null) ? ['Translations '.$spec['locale'], 'spec.locale'] : null,
            // One seed per object: references to its records go by its key.
            DocumentKind::Seed => \is_string($spec['object'] ?? null) ? ['Seed '.$spec['object'], 'spec.object'] : null,
            DocumentKind::Navigation => ['Navigation', 'kind'],
            default => null,
        };
    }
}
