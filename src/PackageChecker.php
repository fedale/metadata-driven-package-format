<?php

declare(strict_types=1);

namespace Fedale\PackageFormat;

use Fedale\PackageFormat\FieldTypes\FieldOwner;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\FieldTypes\ReferenceKind;

/**
 * The structural checks of a package, without metadata-driven: each document against its schema, the
 * settings of every field against the field type catalog, unique ids and names, and every
 * reference naming an item of the package.
 *
 * A package may require others (`spec.requires`, `vendor/name: ^1.2`): given those packages,
 * its references may also name their objects and fields, and its seeds the records of their
 * seeds. It only references them: its ids must differ from theirs, and its views and seeds are
 * of its own objects.
 *
 * What only metadata-driven can tell (a composite form that does not fit its objects, a grid
 * view naming a field that cannot be shown) is checked when the package is installed.
 */
final class PackageChecker
{
    public function __construct(
        private readonly SchemaValidator $schemas,
        private readonly FieldTypeCatalog $fieldTypes,
        private readonly SeedRecords $seedRecords,
    ) {
    }

    /**
     * @param list<Package> $required the packages the package requires, as installed or
     *                                published; each must fit its constraint. A requirement not
     *                                given is a problem: the references to it cannot be checked
     *
     * @return list<Problem> every problem found; empty when the package is valid
     */
    public function check(Package $package, array $required = []): array
    {
        $problems = $this->schemas->validate($package->manifest);
        $valid = [];
        foreach ($package->documents as $document) {
            $found = DocumentKind::Package === $document->kind
                ? [new Problem($document->path, 'kind', new Text('manifest_twice', 'A package has one manifest, %manifest%.', ['manifest' => Format::MANIFEST]))]
                : $this->schemas->validate($document);
            $problems = [...$problems, ...$found];
            // Documents that break their schema are not checked further: their shape is unknown.
            if ([] === $found) {
                $valid[] = $document;
            }
        }

        $index = new PackageIndex($valid);
        $problems = [...$problems, ...$index->problems];
        [$requirements, $requiredSeeds, $found] = $this->requirements($package, $required);
        $problems = [...$problems, ...$found];
        $index->withRequired($requirements);
        $problems = [...$problems, ...self::checkOwnIds($package, $index, $requirements)];
        foreach ($valid as $document) {
            $problems = [...$problems, ...match ($document->kind) {
                DocumentKind::Object => $this->checkObject($document, $index),
                DocumentKind::View => $this->checkView($document, $index),
                DocumentKind::Form => $this->checkForm($document, $index),
                DocumentKind::Workflow => self::checkWorkflow($document, $index),
                DocumentKind::Role => self::checkRole($document, $index),
                DocumentKind::Navigation => self::checkNavigation($document, $index),
                DocumentKind::Dashboard => self::checkDashboard($document, $index),
                default => [],
            }];
        }
        $problems = [...$problems, ...self::checkRoleCycles($valid, $index)];
        $seeds = array_values(array_filter($valid, static fn (Document $document): bool => DocumentKind::Seed === $document->kind));

        return [...$problems, ...$this->checkSeeds($package, $seeds, $index, $requiredSeeds), ...$this->checkMigrations($package->manifest, $index)];
    }

    /**
     * The requirements of `spec.requires` against the packages given: each a valid constraint,
     * each given in a version it allows, none the package itself.
     *
     * @param list<Package> $required
     *
     * @return array{array<string, PackageIndex>, array<string, array<string, true>>, list<Problem>} the indexes of the required
     *                                                                                               packages by name, the keys of their seeds' records by object id, and the problems
     */
    private function requirements(Package $package, array $required): array
    {
        $given = [];
        foreach ($required as $requirement) {
            $given[$requirement->name()] = $requirement;
        }

        $indexes = [];
        $seeds = [];
        $problems = [];
        $requires = $package->manifest->spec['requires'] ?? null;
        foreach (\is_array($requires) ? $requires : [] as $name => $constraint) {
            $name = (string) $name;
            if ('format' === $name) {
                continue;
            }
            $at = 'spec.requires.'.$name;
            if ($name === $package->name()) {
                $problems[] = new Problem($package->manifest->path, $at, new Text('requires_itself', 'A package does not require itself.'));
                continue;
            }
            try {
                $allowed = Constraint::parse(\is_scalar($constraint) ? (string) $constraint : '');
            } catch (\InvalidArgumentException $e) {
                $problems[] = new Problem($package->manifest->path, $at, $e->getMessage());
                continue;
            }
            $requirement = $given[$name] ?? null;
            if (null === $requirement) {
                $problems[] = new Problem($package->manifest->path, $at, new Text('requirement_missing', '%package% is required: it must be installed, or given to check against.', ['package' => $name]));
                continue;
            }
            if (!$allowed->allows($requirement->version())) {
                $problems[] = new Problem($package->manifest->path, $at, new Text('requirement_mismatch', '%package% %version% does not fit %constraint%.', ['package' => $name, 'version' => $requirement->version(), 'constraint' => (string) $allowed]));
                continue;
            }
            $indexes[$name] = new PackageIndex($requirement->documents);
            foreach ($requirement->documentsOf(DocumentKind::Seed) as $seed) {
                $object = \is_string($seed->spec['object'] ?? null) ? $seed->spec['object'] : '';
                $key = \is_string($seed->spec['key'] ?? null) ? $seed->spec['key'] : '';
                try {
                    foreach ($this->seedRecords->of($requirement, $seed) as $record) {
                        $value = $record[$key] ?? null;
                        if (\is_scalar($value) && '' !== trim((string) $value)) {
                            $seeds[$object][trim((string) $value)] = true;
                        }
                    }
                } catch (InvalidPackage) {
                    // A required package was checked when it was published or installed.
                }
            }
        }

        return [$indexes, $seeds, $problems];
    }

    /**
     * The package's own objects, fields and forms may not take an id a required package uses:
     * a reference would name two items.
     *
     * @param array<string, PackageIndex> $requirements
     *
     * @return list<Problem>
     */
    private static function checkOwnIds(Package $package, PackageIndex $index, array $requirements): array
    {
        if ([] === $requirements) {
            return [];
        }
        $problems = [];
        foreach ($package->documents as $document) {
            foreach ($requirements as $name => $required) {
                $taken = match ($document->kind) {
                    DocumentKind::Object => \in_array($document->id, $required->ownIds()['objects'], true),
                    DocumentKind::Form => \in_array($document->id, $required->ownIds()['forms'], true),
                    DocumentKind::Workflow => \in_array($document->id, $required->ownIds()['workflows'], true),
                    DocumentKind::Role => \in_array($document->id, $required->ownIds()['roles'], true),
                    DocumentKind::Dashboard => \in_array($document->id, $required->ownIds()['dashboards'], true),
                    default => false,
                };
                if ($taken) {
                    $problems[] = new Problem($document->path, 'id', new Text('id_of_required', 'Already the id of an item of %package%, which this package requires.', ['package' => $name]));
                }
            }
            if (DocumentKind::Object !== $document->kind) {
                continue;
            }
            foreach (\is_array($document->spec['fields'] ?? null) ? $document->spec['fields'] : [] as $position => $field) {
                $id = \is_array($field) && \is_string($field['id'] ?? null) ? $field['id'] : null;
                foreach ($requirements as $name => $required) {
                    if (null !== $id && \in_array($id, $required->ownIds()['fields'], true)) {
                        $problems[] = new Problem($document->path, \sprintf('spec.fields.%d.id', $position), new Text('field_id_of_required', 'Already the id of a field of %package%, which this package requires.', ['package' => $name]));
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * A migration step copies into a field of the package. Where it copies from may be a field
     * this very version removes: the upgrade checks it against the version installed.
     *
     * @return list<Problem>
     */
    private function checkMigrations(Document $manifest, PackageIndex $index): array
    {
        $problems = [];
        foreach (\is_array($manifest->spec['migrations'] ?? null) ? $manifest->spec['migrations'] : [] as $version => $steps) {
            foreach (\is_array($steps) ? $steps : [] as $i => $step) {
                $to = \is_array($step) && \is_string($step['to'] ?? null) ? $step['to'] : null;
                if (null !== $to && !$index->isOwnField($to)) {
                    $problems[] = new Problem($manifest->path, \sprintf('spec.migrations.%s.%d.to', $version, $i), new Text('no_field', 'No field of the package has the id "%id%".', ['id' => $to]));
                }
            }
        }

        return $problems;
    }

    /**
     * Each seed: its object, its key (a unique field), its records (fields of the object, a
     * key each, once); then what the records point at: the keys of the records of other seeds,
     * and files of the package. Whether a value fits its field is metadata-driven's business, at install.
     *
     * @param list<Document>                     $seeds
     * @param array<string, array<string, true>> $requiredSeeds the keys of the required packages' records, by object id
     *
     * @return list<Problem>
     */
    private function checkSeeds(Package $package, array $seeds, PackageIndex $index, array $requiredSeeds = []): array
    {
        $problems = [];
        $loaded = [];
        foreach ($seeds as $seed) {
            if (isset($seed->spec['records']) === isset($seed->spec['source'])) {
                $problems[] = new Problem($seed->path, 'spec', new Text('seed_source', 'A seed has its records inline (records) or in a CSV file (source): one of the two.'));
                continue;
            }
            $object = \is_string($seed->spec['object'] ?? null) ? $seed->spec['object'] : '';
            if (!$index->hasOwnObject($object)) {
                $problems[] = new Problem($seed->path, 'spec.object', null !== ($owner = $index->requiredPackageOf($object))
                    ? new Text('seed_foreign_object', '"%object%" is an object of %package%: a package seeds its own objects only.', ['object' => $object, 'package' => $owner])
                    : new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $object]));
                continue;
            }
            $fields = $index->fieldsOf($object);
            $key = \is_string($seed->spec['key'] ?? null) ? $seed->spec['key'] : '';
            if (!isset($fields[$key])) {
                $problems[] = new Problem($seed->path, 'spec.key', new Text('object_field_unknown', 'The object has no field "%field%".', ['field' => $key]));
                continue;
            }
            if (true !== ($fields[$key]['unique'] ?? false)) {
                $problems[] = new Problem($seed->path, 'spec.key', new Text('key_not_unique', '"%field%" is not a unique field: a key names one record.', ['field' => $key]));
            }
            try {
                $records = $this->seedRecords->of($package, $seed);
            } catch (InvalidPackage $e) {
                $problems = [...$problems, ...$e->problems];
                continue;
            }

            $keys = [];
            foreach ($records as $i => $record) {
                foreach (array_keys(array_diff_key($record, $fields)) as $name) {
                    $problems[] = new Problem($seed->path, self::recordAt($seed, $i, $name), new Text('object_field_unknown', 'The object has no field "%field%".', ['field' => $name]));
                }
                $value = $record[$key] ?? null;
                $value = \is_scalar($value) ? trim((string) $value) : '';
                if ('' === $value) {
                    $problems[] = new Problem($seed->path, self::recordAt($seed, $i, $key), new Text('key_missing', 'The key is missing: every record has one.'));
                } elseif (isset($keys[$value])) {
                    $problems[] = new Problem($seed->path, self::recordAt($seed, $i, $key), new Text('key_twice', 'Another record has the key "%key%".', ['key' => $value]));
                }
                $keys[$value] = true;
            }
            $loaded[$object] = [$seed, $records, $keys];
        }

        foreach ($loaded as $object => [$seed, $records]) {
            $fields = $index->fieldsOf($object);
            foreach ($records as $i => $record) {
                foreach ($record as $name => $value) {
                    $field = $fields[$name] ?? null;
                    if (null === $field || null === $value || '' === $value) {
                        continue;
                    }
                    $at = self::recordAt($seed, $i, $name);
                    $settings = \is_array($field['settings'] ?? null) ? $field['settings'] : [];
                    $problems = [...$problems, ...match ($field['type'] ?? null) {
                        'relation', 'many_to_many' => $this->referenceProblems($seed->path, $at, $field['type'], $value, \is_string($settings['target'] ?? null) ? $settings['target'] : '', $loaded, $requiredSeeds),
                        'file' => $this->fileProblems($package, $seed->path, $at, true === ($settings['multiple'] ?? false) ? SeedRecords::list($value) : [$value]),
                        default => [],
                    }];
                }
            }
        }

        return $problems;
    }

    /**
     * @param array<string, array{Document, list<array<string, mixed>>, array<string, true>}> $loaded        the seeds, by object id
     * @param array<string, array<string, true>>                                              $requiredSeeds the keys of the required packages' records, by object id
     *
     * @return list<Problem>
     */
    private function referenceProblems(string $path, string $at, string $type, mixed $value, string $target, array $loaded, array $requiredSeeds = []): array
    {
        $known = $loaded[$target][2] ?? $requiredSeeds[$target] ?? null;
        if (null === $known) {
            return [new Problem($path, $at, new Text('reference_without_seed', 'Points at records of "%object%", and the package has no seed for it.', ['object' => $target]))];
        }
        $problems = [];
        // A relation holds one key, written whole; a many-to-many field a list of them.
        $keys = 'many_to_many' === $type ? SeedRecords::list($value) : (\is_scalar($value) ? [trim((string) $value)] : []);
        foreach ($keys as $key) {
            if (!isset($known[$key])) {
                $problems[] = new Problem($path, $at, new Text('reference_unknown', 'No record of the seed of "%object%" has the key "%key%".', ['object' => $target, 'key' => $key]));
            }
        }

        return $problems;
    }

    /**
     * @param list<mixed> $paths
     *
     * @return list<Problem>
     */
    private function fileProblems(Package $package, string $path, string $at, array $paths): array
    {
        $problems = [];
        foreach ($paths as $file) {
            if (!\is_string($file) || !$package->has($file)) {
                $problems[] = new Problem($path, $at, new Text('no_file', 'No file "%file%" in the package.', ['file' => \is_scalar($file) ? (string) $file : '?']));
            }
        }

        return $problems;
    }

    /**
     * Where a record's value is: "spec.records.0.name" inline, "seeds/products.csv:2.name" in a
     * CSV file (its line, the header being line 1).
     */
    private static function recordAt(Document $seed, int $i, string $field): string
    {
        return \is_string($seed->spec['source'] ?? null)
            ? \sprintf('%s:%d.%s', $seed->spec['source'], $i + 2, $field)
            : \sprintf('spec.records.%d.%s', $i, $field);
    }

    /**
     * @return list<Problem>
     */
    private function checkObject(Document $object, PackageIndex $index): array
    {
        $problems = [];
        /** @var list<array<string, mixed>> $fields the schema guarantees a list of maps */
        $fields = $object->spec['fields'];
        foreach ($fields as $position => $field) {
            $at = \sprintf('spec.fields.%d', $position);
            $type = \is_string($field['type']) ? $field['type'] : '';
            /** @var array<string, mixed> $settings */
            $settings = \is_array($field['settings'] ?? null) ? $field['settings'] : [];
            foreach ($this->fieldTypes->problems($type, $settings) as $key => $messages) {
                foreach ($messages as $message) {
                    $problems[] = new Problem($object->path, '' === $key ? $at.'.type' : $at.'.settings.'.$key, $message);
                }
            }
            foreach ($this->fieldTypes->references($type, $settings) as $reference) {
                $message = ReferenceKind::Object === $reference->kind
                    ? ($index->hasObject($reference->id) ? null : new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $reference->id]))
                    : $this->fieldReferenceProblem($reference->id, $reference->of, $object->id, $settings, $index);
                if (null !== $message) {
                    $problems[] = new Problem($object->path, $at.'.settings.'.$reference->setting, $message);
                }
            }
            if ('write' === ($field['restricted'] ?? null) && $this->fieldTypes->isComputed($type)) {
                $problems[] = new Problem($object->path, $at.'.restricted', new Text('restricted_computed', 'The field is computed, nobody writes it: restrict it for reading.'));
            }
            if ('read' === ($field['restricted'] ?? null) && ($field['id'] ?? null) === ($object->spec['label_field'] ?? null)) {
                $problems[] = new Problem($object->path, $at.'.restricted', new Text('restricted_label_field', 'The field names the records wherever a relation points at them: choose another label field, or restrict it for writing only.'));
            }
            $condition = $field['condition'] ?? null;
            if (\is_array($condition) && \is_string($condition['field'] ?? null)) {
                $message = $condition['field'] === $field['id']
                    ? new Text('condition_on_itself', 'A field cannot depend on itself.')
                    : $this->ownFieldProblem($condition['field'], $object->id, $index);
                if (null !== $message) {
                    $problems[] = new Problem($object->path, $at.'.condition.field', $message);
                }
            }
        }

        $own = [];
        if (\is_string($object->spec['label_field'] ?? null)) {
            $own['spec.label_field'] = $object->spec['label_field'];
        }
        $search = $object->spec['search'] ?? null;
        foreach (\is_array($search) && \is_array($search['fields'] ?? null) ? $search['fields'] : [] as $i => $id) {
            $own['spec.search.fields.'.$i] = $id;
        }
        foreach (\is_array($object->spec['unique_together'] ?? null) ? $object->spec['unique_together'] : [] as $i => $set) {
            foreach (\is_array($set) ? $set : [] as $j => $id) {
                $own[\sprintf('spec.unique_together.%d.%d', $i, $j)] = $id;
            }
        }
        foreach ($own as $at => $id) {
            $message = \is_string($id) ? $this->ownFieldProblem($id, $object->id, $index) : null;
            if (null !== $message) {
                $problems[] = new Problem($object->path, $at, $message);
            }
        }

        return $problems;
    }

    /**
     * @param array<string, mixed> $settings the settings of the field holding the reference
     */
    private function fieldReferenceProblem(string $id, ?FieldOwner $of, string $objectId, array $settings, PackageIndex $index): ?Text
    {
        $owner = match ($of) {
            FieldOwner::Own, null => $objectId,
            FieldOwner::Target => \is_string($settings['target'] ?? null) ? $settings['target'] : null,
            FieldOwner::Through => \is_string($settings['through'] ?? null) ? $settings['through'] : null,
        };
        if (null === $owner) {
            return new Text('field_owner_unset', 'Names a field of the object in the setting "%setting%", which is not set.', ['setting' => FieldOwner::Target === $of ? 'target' : 'through']);
        }

        return $this->ownFieldProblem($id, $owner, $index);
    }

    private function ownFieldProblem(string $fieldId, string $objectId, PackageIndex $index): ?Text
    {
        $owner = $index->ownerOf($fieldId);
        if (null === $owner) {
            return new Text('no_field', 'No field of the package has the id "%id%".', ['id' => $fieldId]);
        }

        return $owner === $objectId ? null : new Text('field_of_another', '"%field%" is a field of "%owner%", not of "%object%".', ['field' => $fieldId, 'owner' => $owner, 'object' => $objectId]);
    }

    /**
     * A workflow's references: its trigger's object and its steps', objects of the package or of
     * a package it requires, the one a notify step links to included when it is an id; the
     * workflow each run_workflow step calls, a workflow of either. Its fields are named by name, within their object: whether they exist, and the rest of the
     * definition, is metadata-driven's to check, at install.
     *
     * @return list<Problem>
     */
    private static function checkWorkflow(Document $workflow, PackageIndex $index): array
    {
        /** @var array<string, mixed> $definition the schema guarantees a map */
        $definition = $workflow->spec['definition'];
        $trigger = \is_array($definition['trigger'] ?? null) ? $definition['trigger'] : [];
        $problems = [];
        if (\is_string($trigger['object'] ?? null) && !$index->hasObject($trigger['object'])) {
            $problems[] = new Problem($workflow->path, 'spec.definition.trigger.object', new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $trigger['object']]));
        }

        return [...$problems, ...self::checkSteps($workflow->path, 'spec.definition.steps', $definition['steps'] ?? null, $index)];
    }

    /**
     * @return list<Problem>
     */
    private static function checkSteps(string $path, string $at, mixed $steps, PackageIndex $index): array
    {
        $problems = [];
        foreach (\is_array($steps) ? $steps : [] as $i => $step) {
            if (!\is_array($step)) {
                continue;
            }
            $here = $at.'.'.$i;
            if (\is_string($step['object'] ?? null) && !$index->hasObject($step['object'])) {
                $problems[] = new Problem($path, $here.'.object', new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $step['object']]));
            }
            // A name, as packages wrote it before 2.12, is the workspace's to resolve.
            $linked = \is_array($step['link'] ?? null) ? $step['link']['object'] ?? null : null;
            if (\is_string($linked) && WorkflowLinks::isId($linked) && !$index->hasObject($linked)) {
                $problems[] = new Problem($path, $here.'.link.object', new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $linked]));
            }
            if ('run_workflow' === ($step['type'] ?? null) && \is_string($step['workflow'] ?? null) && !$index->hasWorkflow($step['workflow'])) {
                $problems[] = new Problem($path, $here.'.workflow', new Text('no_workflow', 'No workflow of the package has the id "%id%".', ['id' => $step['workflow']]));
            }
            foreach (\is_array($step['branches'] ?? null) ? $step['branches'] : [] as $b => $branch) {
                $problems = [...$problems, ...self::checkSteps($path, $here.'.branches.'.$b.'.steps', \is_array($branch) ? ($branch['steps'] ?? null) : null, $index)];
            }
            $problems = [...$problems, ...self::checkSteps($path, $here.'.steps', $step['steps'] ?? null, $index)];
        }

        return $problems;
    }

    /**
     * A role's references: the objects whose records it acts on, each once; the restricted fields
     * it reads or writes, each once, restricted for what it gives (a field restricted for writing
     * only has no read permission); the workflows it runs, manual ones (only those have a run
     * permission); the roles it includes. Each of the package or of a package it requires. That it gives no administration right is the schema's:
     * it has no way to name one.
     *
     * @return list<Problem>
     */
    private static function checkRole(Document $role, PackageIndex $index): array
    {
        $problems = [];
        $seen = [];
        foreach (\is_array($role->spec['records'] ?? null) ? $role->spec['records'] : [] as $i => $grant) {
            $object = \is_array($grant) && \is_string($grant['object'] ?? null) ? $grant['object'] : null;
            if (null === $object) {
                continue;
            }
            $at = \sprintf('spec.records.%d.object', $i);
            if (!$index->hasObject($object)) {
                $problems[] = new Problem($role->path, $at, new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $object]));
            } elseif (isset($seen[$object])) {
                $problems[] = new Problem($role->path, $at, new Text('role_object_twice', 'The role names "%object%" already: list all its actions once.', ['object' => $object]));
            }
            $seen[$object] = true;
        }
        $seen = [];
        foreach (\is_array($role->spec['fields'] ?? null) ? $role->spec['fields'] : [] as $i => $grant) {
            $id = \is_array($grant) && \is_string($grant['field'] ?? null) ? $grant['field'] : null;
            if (null === $id) {
                continue;
            }
            $at = \sprintf('spec.fields.%d.field', $i);
            $field = $index->field($id);
            $restricted = $field['restricted'] ?? null;
            $actions = \is_array($grant['actions'] ?? null) ? $grant['actions'] : [];
            if (null === $field) {
                $problems[] = new Problem($role->path, $at, new Text('no_field', 'No field of the package has the id "%id%".', ['id' => $id]));
            } elseif (isset($seen[$id])) {
                $problems[] = new Problem($role->path, $at, new Text('role_field_twice', 'The role names "%field%" already: list all its actions once.', ['field' => $id]));
            } elseif (null === $restricted) {
                $problems[] = new Problem($role->path, $at, new Text('role_field_not_restricted', '"%field%" is not restricted: whoever reads and writes its records reads and writes it, there is nothing to allow.', ['field' => $id]));
            } elseif ('write' === $restricted && \in_array('read', $actions, true)) {
                $problems[] = new Problem($role->path, \sprintf('spec.fields.%d.actions', $i), new Text('role_field_not_read_restricted', '"%field%" is restricted for writing only: whoever reads its records reads it, there is no reading to allow.', ['field' => $id]));
            }
            $seen[$id] = true;
        }
        foreach (\is_array($role->spec['workflows'] ?? null) ? $role->spec['workflows'] : [] as $i => $workflow) {
            if (!\is_string($workflow)) {
                continue;
            }
            $at = \sprintf('spec.workflows.%d', $i);
            if (!$index->hasWorkflow($workflow)) {
                $problems[] = new Problem($role->path, $at, new Text('no_workflow', 'No workflow of the package has the id "%id%".', ['id' => $workflow]));
            } elseif (!$index->isManualWorkflow($workflow)) {
                $problems[] = new Problem($role->path, $at, new Text('role_workflow_not_manual', '"%workflow%" is not started by hand (its trigger is not manual): nobody runs it, there is nothing to allow.', ['workflow' => $workflow]));
            }
        }
        foreach (\is_array($role->spec['includes'] ?? null) ? $role->spec['includes'] : [] as $i => $included) {
            if (!\is_string($included)) {
                continue;
            }
            $at = \sprintf('spec.includes.%d', $i);
            if ($included === $role->id) {
                $problems[] = new Problem($role->path, $at, new Text('role_includes_itself', 'A role does not include itself.'));
            } elseif (!$index->hasRole($included)) {
                $problems[] = new Problem($role->path, $at, new Text('no_role', 'No role of the package has the id "%id%".', ['id' => $included]));
            }
        }

        return $problems;
    }

    /**
     * Roles including each other in a circle, which metadata-driven's roles can't do: one problem
     * per circle found, on the role it closes at. A depth-first search with three colours, each
     * role visited once, so that a package of many roles costs linear time, not one walk per path.
     *
     * @param list<Document> $documents
     *
     * @return list<Problem>
     */
    private static function checkRoleCycles(array $documents, PackageIndex $index): array
    {
        $roles = $index->ownRoles();
        $paths = [];
        foreach ($documents as $document) {
            if (DocumentKind::Role === $document->kind) {
                $paths[$document->id] = $document->path;
            }
        }
        /** @var array<string, 1|2> $colours 1 on the current path, 2 done; absent, not visited */
        $colours = [];
        $problems = [];
        foreach (array_keys($roles) as $start) {
            if (!isset($colours[$start])) {
                self::visitRole($start, $roles, $colours, [], $paths, $problems);
            }
        }

        return $problems;
    }

    /**
     * @param array<string, list<string>> $roles
     * @param array<string, 1|2>          $colours
     * @param list<string>                $trail    the roles from the search's start to this one
     * @param array<string, string>       $paths
     * @param list<Problem>               $problems
     */
    private static function visitRole(string $role, array $roles, array &$colours, array $trail, array $paths, array &$problems): void
    {
        $colours[$role] = 1;
        $trail[] = $role;
        foreach ($roles[$role] ?? [] as $included) {
            // The own roles only: a required package's were checked there.
            if (!isset($roles[$included]) || $included === $role) {
                continue;
            }
            if (1 === ($colours[$included] ?? null)) {
                $circle = \array_slice($trail, (int) array_search($included, $trail, true));
                $problems[] = new Problem($paths[$included] ?? '', 'spec.includes', new Text('role_cycle', 'The roles include each other in a circle: %roles%.', ['roles' => implode(' → ', [...$circle, $included])]));
            } elseif (!isset($colours[$included])) {
                self::visitRole($included, $roles, $colours, $trail, $paths, $problems);
            }
        }
        $colours[$role] = 2;
    }

    /**
     * The sections' items, each naming an object, a form, a grid view or a dashboard of the package
     * or of a package it requires, once in the whole navigation; the sections' ids and names, once each;
     * the hidden objects, the package's own, and in no section.
     *
     * @return list<Problem>
     */
    private static function checkNavigation(Document $navigation, PackageIndex $index): array
    {
        $problems = [];
        /** @var array{id: array<string, true>, name: array<string, true>} $seen */
        $seen = ['id' => [], 'name' => []];
        $targets = [];
        foreach (\is_array($navigation->spec['sections'] ?? null) ? $navigation->spec['sections'] : [] as $s => $section) {
            if (!\is_array($section)) {
                continue;
            }
            $at = 'spec.sections.'.$s;
            foreach (['id', 'name'] as $key) {
                $value = \is_string($section[$key] ?? null) ? $section[$key] : null;
                if (null === $value) {
                    continue;
                }
                if (isset($seen[$key][$value])) {
                    $problems[] = new Problem($navigation->path, $at.'.'.$key, new Text('section_twice', 'Another section has the %key% "%value%".', ['key' => $key, 'value' => $value]));
                }
                $seen[$key][$value] = true;
            }
            foreach (\is_array($section['items'] ?? null) ? $section['items'] : [] as $i => $item) {
                if (!\is_array($item)) {
                    continue;
                }
                $kind = array_key_first($item);
                $id = $item[$kind] ?? null;
                if (!\is_string($kind) || !\is_string($id)) {
                    continue;
                }
                $here = \sprintf('%s.items.%d.%s', $at, $i, $kind);
                $message = match ($kind) {
                    'object' => $index->hasObject($id) ? null : new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $id]),
                    'form' => $index->hasForm($id) ? null : new Text('no_form', 'No form of the package has the id "%id%".', ['id' => $id]),
                    'dashboard' => $index->hasDashboard($id) ? null : new Text('no_dashboard', 'No dashboard of the package has the id "%id%".', ['id' => $id]),
                    'view' => match ($index->viewKind($id)) {
                        null => new Text('no_view', 'No view of the package has the id "%id%".', ['id' => $id]),
                        'grid' => null,
                        default => new Text('navigation_view_not_grid', '"%view%" is a form view: a section lists records, through a grid view.', ['view' => $id]),
                    },
                    default => null,
                };
                if (null === $message && isset($targets[$kind.' '.$id])) {
                    $message = new Text('navigation_item_twice', 'Already in the navigation, at %at%.', ['at' => $targets[$kind.' '.$id]]);
                }
                $targets[$kind.' '.$id] ??= $here;
                if (null !== $message) {
                    $problems[] = new Problem($navigation->path, $here, $message);
                }
            }
        }
        foreach (\is_array($navigation->spec['hidden'] ?? null) ? $navigation->spec['hidden'] : [] as $i => $object) {
            if (!\is_string($object)) {
                continue;
            }
            $at = 'spec.hidden.'.$i;
            if (!$index->hasOwnObject($object)) {
                $problems[] = new Problem($navigation->path, $at, null !== ($owner = $index->requiredPackageOf($object))
                    ? new Text('hidden_foreign_object', '"%object%" is an object of %package%: a package hides its own objects only.', ['object' => $object, 'package' => $owner])
                    : new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $object]));
            } elseif (isset($targets['object '.$object])) {
                $problems[] = new Problem($navigation->path, $at, new Text('hidden_in_section', 'The object is in a section, at %at%: it can\'t be hidden as well.', ['at' => $targets['object '.$object]]));
            }
        }

        return $problems;
    }

    /**
     * A dashboard's references: the roles that see it, the object of each filter and those its
     * fields are of, the object of each tile, all of the package or of a package it requires.
     * Its fields are named by name, within their object: whether they exist, and the rest of the
     * definition, is metadata-driven's to check, at install.
     *
     * @return list<Problem>
     */
    private static function checkDashboard(Document $dashboard, PackageIndex $index): array
    {
        /** @var array<string, mixed> $definition the schema guarantees a map */
        $definition = $dashboard->spec['definition'];
        $problems = [];
        foreach (\is_array($definition['roles'] ?? null) ? $definition['roles'] : [] as $i => $role) {
            if (\is_string($role) && !$index->hasRole($role)) {
                $problems[] = new Problem($dashboard->path, 'spec.definition.roles.'.$i, new Text('no_role', 'No role of the package has the id "%id%".', ['id' => $role]));
            }
        }
        $objects = [];
        foreach (['filters', 'tiles'] as $list) {
            foreach (\is_array($definition[$list] ?? null) ? $definition[$list] : [] as $i => $entry) {
                if (!\is_array($entry)) {
                    continue;
                }
                $at = \sprintf('spec.definition.%s.%s', $list, $i);
                if (\is_string($entry['object'] ?? null)) {
                    $objects[$at.'.object'] = $entry['object'];
                }
                // A filter says on which field of each object it is: the objects are the keys.
                foreach ('filters' === $list && \is_array($entry['fields'] ?? null) ? array_keys($entry['fields']) : [] as $object) {
                    $objects[$at.'.fields.'.$object] = (string) $object;
                }
            }
        }
        foreach ($objects as $at => $object) {
            if (!$index->hasObject($object)) {
                $problems[] = new Problem($dashboard->path, $at, new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $object]));
            }
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function checkView(Document $view, PackageIndex $index): array
    {
        $object = $view->spec['object'];

        if (!\is_string($object) || $index->hasOwnObject($object)) {
            return [];
        }
        $owner = $index->requiredPackageOf($object);

        return [new Problem($view->path, 'spec.object', null !== $owner
            ? new Text('view_foreign_object', '"%object%" is an object of %package%: a package adds views to its own objects only.', ['object' => $object, 'package' => $owner])
            : new Text('no_object', 'No object of the package has the id "%id%".', ['id' => $object]))];
    }

    /**
     * @return list<Problem>
     */
    private function checkForm(Document $form, PackageIndex $index): array
    {
        /** @var array<string, mixed> $definition the schema guarantees a map */
        $definition = $form->spec['definition'];

        return $this->checkFormNode($form->path, 'spec.definition', $definition, $index);
    }

    /**
     * A node of a composite form: its object, and for a section the relation field (via) of
     * that object pointing at the parent's.
     *
     * @param array<string, mixed> $node
     *
     * @return list<Problem>
     */
    private function checkFormNode(string $path, string $at, array $node, PackageIndex $index): array
    {
        $object = $node['object'] ?? null;
        if (!\is_string($object) || !$index->hasObject($object)) {
            return [new Problem($path, $at.'.object', \is_string($object) ? new Text('form_object_unknown', 'Must be the id of an object of the package, "%object%" is none.', ['object' => $object]) : new Text('form_object_required', 'Must be the id of an object of the package.'))];
        }

        $problems = [];
        $via = $node['via'] ?? null;
        if (\is_string($via)) {
            $message = $this->ownFieldProblem($via, $object, $index);
            if (null !== $message) {
                $problems[] = new Problem($path, $at.'.via', $message);
            }
        }
        foreach (\is_array($node['sections'] ?? null) ? $node['sections'] : [] as $i => $section) {
            if (!\is_array($section)) {
                $problems[] = new Problem($path, $at.'.sections.'.$i, new Text('section_invalid', 'A section is a map.'));
                continue;
            }
            if (!\is_string($section['via'] ?? null)) {
                $problems[] = new Problem($path, $at.'.sections.'.$i.'.via', new Text('section_via_required', 'Must be the id of the relation field of the section\'s object pointing at its parent.'));
            }
            /** @var array<string, mixed> $section */
            $problems = [...$problems, ...$this->checkFormNode($path, $at.'.sections.'.$i, $section, $index)];
        }

        return $problems;
    }
}
