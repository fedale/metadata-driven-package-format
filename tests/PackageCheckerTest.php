<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Tests;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\PackageChecker;
use Fedale\PackageFormat\PackageDirectory;
use Fedale\PackageFormat\SchemaValidator;
use Fedale\PackageFormat\SeedRecords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageCheckerTest extends TestCase
{
    public const string FIXTURE = __DIR__.'/Fixtures/shop';

    public function testTheExamplePackageIsValid(): void
    {
        self::assertSame([], self::checker()->check(self::fixture()));
    }

    public function testAnObjectMaySayItsKey(): void
    {
        $package = self::fixture();
        foreach (['uuid', 'integer'] as $key) {
            $documents = array_map(static fn (Document $document): Document => 'objects/product.yaml' === $document->path ? new Document($document->kind, $document->id, self::spec(['key' => $key] + $document->spec), $document->path) : $document, $package->documents);

            self::assertSame([], self::checker()->check(new Package($package->manifest, $documents, $package->directory)), $key);
        }
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $change the new spec of the document
     */
    #[DataProvider('brokenPackages')]
    public function testReportsWhereAPackageIsBroken(string $path, \Closure $change, string $expected): void
    {
        $package = self::fixture();
        $changed = static fn (Document $document): Document => new Document($document->kind, $document->id, self::spec($change($document->spec)), $document->path);
        $documents = array_map(static fn (Document $document): Document => $document->path === $path ? $changed($document) : $document, $package->documents);
        $manifest = 'package.yaml' === $path ? $changed($package->manifest) : $package->manifest;

        $problems = array_map(strval(...), self::checker()->check(new Package($manifest, $documents, $package->directory)));

        self::assertContains($expected, $problems, implode("\n", $problems));
    }

    /**
     * @return iterable<string, array{string, \Closure(array<mixed>): array<mixed>, string}>
     */
    public static function brokenPackages(): iterable
    {
        $product = 'objects/product.yaml';
        /** @param array<string, mixed> $changes */
        $field = static fn (int $position, array $changes): \Closure => static function (array $spec) use ($position, $changes): array {
            $fields = self::map($spec['fields'] ?? null);
            $fields[$position] = $changes + self::map($fields[$position] ?? null);
            $spec['fields'] = $fields;

            return $spec;
        };

        yield 'a version that is not semver' => ['package.yaml', static fn (array $spec): array => ['version' => '1.0'] + $spec, 'package.yaml: spec.version: The string should match pattern: ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'];
        yield 'a manifest without license' => ['package.yaml', static fn (array $spec): array => array_diff_key($spec, ['license' => 0]), 'package.yaml: spec: The required properties (license) are missing'];
        yield 'an object without label' => [$product, static fn (array $spec): array => array_diff_key($spec, ['label' => 0]), 'objects/product.yaml: spec: The required properties (label) are missing'];
        yield 'a key of no type' => [$product, static fn (array $spec): array => ['key' => 'serial'] + $spec, 'objects/product.yaml: spec.key: The data should match one item from enum'];
        yield 'an unknown field type' => [$product, $field(0, ['type' => 'colour']), 'objects/product.yaml: spec.fields.0.type: Unknown field type "colour" (known: text, number, boolean, date, rollup, formula, time, color, country, language, currency, email, tel, url, select, status, password, file, relation, many_to_many, tags).'];
        yield 'an unknown setting' => [$product, $field(0, ['settings' => ['colour' => 'red']]), 'objects/product.yaml: spec.fields.0.settings.colour: Unknown setting (type "text" has maxLength, multiline, pattern, patternMessage).'];
        yield 'a setting out of range' => [$product, $field(6, ['settings' => ['maxSize' => 500]]), 'objects/product.yaml: spec.fields.6.settings.maxSize: Must be between 1 and 100.'];
        yield 'a choice outside its values' => [$product, $field(4, ['settings' => ['target' => 'acme.category', 'onDelete' => 'archive']]), 'objects/product.yaml: spec.fields.4.settings.onDelete: Must be one of set_null, restrict, cascade.'];
        yield 'a relation without target' => [$product, $field(4, ['settings' => []]), 'objects/product.yaml: spec.fields.4.settings.target: Required: the id of an object of the package.'];
        yield 'a target outside the package' => [$product, $field(5, ['settings' => ['target' => 'acme.colour']]), 'objects/product.yaml: spec.fields.5.settings.target: No object of the package has the id "acme.colour".'];
        yield 'a cascade through a field of another object' => [$product, $field(4, ['settings' => ['target' => 'acme.category', 'dependsOn' => 'acme.product.kind', 'dependsVia' => 'acme.tag.name']]), 'objects/product.yaml: spec.fields.4.settings.dependsVia: "acme.tag.name" is a field of "acme.tag", not of "acme.category".'];
        yield 'a condition on itself' => [$product, $field(3, ['condition' => ['field' => 'acme.product.seats', 'values' => ['4']]]), 'objects/product.yaml: spec.fields.3.condition.field: A field cannot depend on itself.'];
        yield 'a label field of another object' => [$product, static fn (array $spec): array => ['label_field' => 'acme.tag.name'] + $spec, 'objects/product.yaml: spec.label_field: "acme.tag.name" is a field of "acme.tag", not of "acme.product".'];
        yield 'two fields with one name' => [$product, $field(1, ['name' => 'name']), 'objects/product.yaml: spec.fields.1.name: Another field of the object has this name.'];
        yield 'a field id used twice' => ['objects/tag.yaml', $field(0, ['id' => 'acme.product.name']), 'objects/tag.yaml: spec.fields.0.id: Already the id of a field of "acme.product".'];
        yield 'two objects with one name' => ['objects/tag.yaml', static fn (array $spec): array => ['name' => 'product'] + $spec, 'objects/tag.yaml: spec.name: Same as in objects/product.yaml.'];
        yield 'a view of no object' => ['views/product.grid.main.yaml', static fn (array $spec): array => ['object' => 'acme.order'] + $spec, 'views/product.grid.main.yaml: spec.object: No object of the package has the id "acme.order".'];
        $inline = static fn (array $records): \Closure => static fn (array $spec): array => ['records' => $records] + array_diff_key($spec, ['source' => true]);
        $chair = ['sku' => 'OSL-01', 'name' => 'Oslo chair', 'category' => 'Chairs'];
        yield 'a seed keyed on a field that is not unique' => ['seeds/product.yaml', static fn (array $spec): array => ['key' => 'name'] + $spec, 'seeds/product.yaml: spec.key: "name" is not a unique field: a key names one record.'];
        yield 'a seed of no object' => ['seeds/tag.yaml', static fn (array $spec): array => ['object' => 'acme.colour'] + $spec, 'seeds/tag.yaml: spec.object: No object of the package has the id "acme.colour".'];
        yield 'a seed with both records and a source' => ['seeds/tag.yaml', static fn (array $spec): array => ['source' => 'seeds/tags.csv'] + $spec, 'seeds/tag.yaml: spec: A seed has its records inline (records) or in a CSV file (source): one of the two.'];
        yield 'a record with an unknown field' => ['seeds/category.yaml', static fn (array $spec): array => ['records' => [['title' => 'Chairs', 'colour' => 'red']]] + $spec, 'seeds/category.yaml: spec.records.0.colour: The object has no field "colour".'];
        yield 'two records with one key' => ['seeds/category.yaml', static fn (array $spec): array => ['records' => [['title' => 'Chairs'], ['title' => 'Chairs']]] + $spec, 'seeds/category.yaml: spec.records.1.title: Another record has the key "Chairs".'];
        yield 'a record without its key' => ['seeds/category.yaml', static fn (array $spec): array => ['records' => [['title' => ' ']]] + $spec, 'seeds/category.yaml: spec.records.0.title: The key is missing: every record has one.'];
        yield 'a relation to no record' => ['seeds/product.yaml', $inline([['category' => 'Sofas'] + $chair]), 'seeds/product.yaml: spec.records.0.category: No record of the seed of "acme.category" has the key "Sofas".'];
        yield 'a link to no record' => ['seeds/product.yaml', $inline([['tags' => ['new', 'oak']] + $chair]), 'seeds/product.yaml: spec.records.0.tags: No record of the seed of "acme.tag" has the key "oak".'];
        yield 'a file outside the package' => ['seeds/product.yaml', $inline([['photo' => '../../../composer.json'] + $chair]), 'seeds/product.yaml: spec.records.0.photo: No file "../../../composer.json" in the package.'];
        yield 'a source the package lacks' => ['seeds/product.yaml', static fn (array $spec): array => ['source' => 'seeds/missing.csv'] + $spec, 'seeds/product.yaml: spec.source: No file "seeds/missing.csv" in the package.'];
        yield 'a section via a field of another object' => ['forms/catalogue.yaml', static function (array $spec): array {
            $definition = self::map($spec['definition'] ?? null);
            $sections = self::map($definition['sections'] ?? null);
            $sections[0] = ['via' => 'acme.category.title'] + self::map($sections[0] ?? null);
            $definition['sections'] = $sections;
            $spec['definition'] = $definition;

            return $spec;
        }, 'forms/catalogue.yaml: spec.definition.sections.0.via: "acme.category.title" is a field of "acme.category", not of "acme.product".'];
        $restock = 'workflows/restock.yaml';
        /** @param \Closure(array<mixed>): array<mixed> $change */
        $definition = static fn (\Closure $change): \Closure => static function (array $spec) use ($change): array {
            $spec['definition'] = $change(self::map($spec['definition'] ?? null));

            return $spec;
        };
        yield 'a workflow on no object' => [$restock, $definition(static fn (array $definition): array => ['trigger' => ['object' => 'acme.order'] + self::map($definition['trigger'] ?? null)] + $definition), 'workflows/restock.yaml: spec.definition.trigger.object: No object of the package has the id "acme.order".'];
        yield 'a step on no object' => [$restock, $definition(static function (array $definition): array {
            $steps = self::map($definition['steps'] ?? null);
            $steps[2] = ['object' => 'acme.order'] + self::map($steps[2] ?? null);
            $definition['steps'] = $steps;

            return $definition;
        }), 'workflows/restock.yaml: spec.definition.steps.2.object: No object of the package has the id "acme.order".'];
        yield 'a call to no workflow' => [$restock, $definition(static function (array $definition): array {
            $steps = self::map($definition['steps'] ?? null);
            $steps[0] = ['key' => 'check', 'type' => 'if', 'branches' => [['steps' => [['key' => 'call', 'type' => 'run_workflow', 'workflow' => 'acme.workflow.nothing']]]]];
            $definition['steps'] = $steps;

            return $definition;
        }), 'workflows/restock.yaml: spec.definition.steps.0.branches.0.steps.0.workflow: No workflow of the package has the id "acme.workflow.nothing".'];
        yield 'a link to no object' => [$restock, $definition(static function (array $definition): array {
            $steps = self::map($definition['steps'] ?? null);
            $steps[0] = ['key' => 'check', 'type' => 'if', 'branches' => [['steps' => [['key' => 'tell', 'type' => 'notify', 'to' => [['role' => 'ROLE_A']], 'title' => 'Empty', 'link' => ['object' => 'acme.order', 'id' => '1']]]]]];

            return ['steps' => $steps] + $definition;
        }), 'workflows/restock.yaml: spec.definition.steps.0.branches.0.steps.0.link.object: No object of the package has the id "acme.order".'];
        yield 'a workflow on a platform event' => [$restock, $definition(static fn (array $definition): array => ['trigger' => ['on' => 'member_added']] + $definition), 'workflows/restock.yaml: spec.definition.trigger.on: The data should match one item from enum'];
        yield 'two workflows with one name' => ['workflows/tag_name.yaml', static fn (array $spec): array => ['name' => 'Restock'] + $spec, 'workflows/tag_name.yaml: spec.name: Same as in workflows/restock.yaml.'];

        $clerk = 'roles/clerk.yaml';
        yield 'a role name that is no role name' => [$clerk, static fn (array $spec): array => ['name' => 'clerk'] + $spec, 'roles/clerk.yaml: spec.name: The string should match pattern: ^ROLE_[A-Z0-9_]{1,59}$'];
        yield 'an administration right in a role' => [$clerk, static fn (array $spec): array => ['permissions' => ['admin.members']] + $spec, 'roles/clerk.yaml: spec: Additional object properties are not allowed: permissions'];
        yield 'an action that is none' => [$clerk, static fn (array $spec): array => ['records' => [['object' => 'acme.product', 'actions' => ['export']]]] + $spec, 'roles/clerk.yaml: spec.records.0.actions.0: The data should match one item from enum'];
        yield 'a role on no object' => [$clerk, static fn (array $spec): array => ['records' => [['object' => 'acme.order', 'actions' => ['read']]]] + $spec, 'roles/clerk.yaml: spec.records.0.object: No object of the package has the id "acme.order".'];
        yield 'an object twice in a role' => [$clerk, static fn (array $spec): array => ['records' => [['object' => 'acme.tag', 'actions' => ['read']], ['object' => 'acme.tag', 'actions' => ['create']]]] + $spec, 'roles/clerk.yaml: spec.records.1.object: The role names "acme.tag" already: list all its actions once.'];
        yield 'a role running no workflow' => [$clerk, static fn (array $spec): array => ['workflows' => ['acme.workflow.nothing']] + $spec, 'roles/clerk.yaml: spec.workflows.0: No workflow of the package has the id "acme.workflow.nothing".'];
        yield 'a role running a workflow nobody starts' => [$clerk, static fn (array $spec): array => ['workflows' => ['acme.workflow.restock']] + $spec, 'roles/clerk.yaml: spec.workflows.0: "acme.workflow.restock" is not started by hand (its trigger is not manual): nobody runs it, there is nothing to allow.'];
        yield 'a role including no role' => [$clerk, static fn (array $spec): array => ['includes' => ['acme.role.manager']] + $spec, 'roles/clerk.yaml: spec.includes.0: No role of the package has the id "acme.role.manager".'];
        yield 'a restriction of no kind' => [$product, $field(3, ['restricted' => 'hidden']), 'objects/product.yaml: spec.fields.3.restricted: The data should match one item from enum'];
        yield 'a computed field restricted for writing' => [$product, $field(1, ['type' => 'formula', 'settings' => ['expression' => '{seats} * 2'], 'restricted' => 'write']), 'objects/product.yaml: spec.fields.1.restricted: The field is computed, nobody writes it: restrict it for reading.'];
        yield 'the label field restricted for reading' => [$product, $field(0, ['restricted' => 'read']), 'objects/product.yaml: spec.fields.0.restricted: The field names the records wherever a relation points at them: choose another label field, or restrict it for writing only.'];
        $fields = static fn (array $grants): \Closure => static fn (array $spec): array => ['fields' => $grants] + $spec;
        yield 'a field action that is none' => [$clerk, $fields([['field' => 'acme.product.seats', 'actions' => ['delete']]]), 'roles/clerk.yaml: spec.fields.0.actions.0: The data should match one item from enum'];
        yield 'a role on no field' => [$clerk, $fields([['field' => 'acme.product.colour', 'actions' => ['write']]]), 'roles/clerk.yaml: spec.fields.0.field: No field of the package has the id "acme.product.colour".'];
        yield 'a field twice in a role' => [$clerk, $fields([['field' => 'acme.product.seats', 'actions' => ['write']], ['field' => 'acme.product.seats', 'actions' => ['write']]]), 'roles/clerk.yaml: spec.fields.1.field: The role names "acme.product.seats" already: list all its actions once.'];
        yield 'a role on a field not restricted' => [$clerk, $fields([['field' => 'acme.product.name', 'actions' => ['read', 'write']]]), 'roles/clerk.yaml: spec.fields.0.field: "acme.product.name" is not restricted: whoever reads and writes its records reads and writes it, there is nothing to allow.'];
        yield 'reading a field restricted for writing only' => [$clerk, $fields([['field' => 'acme.product.seats', 'actions' => ['read', 'write']]]), 'roles/clerk.yaml: spec.fields.0.actions: "acme.product.seats" is restricted for writing only: whoever reads its records reads it, there is no reading to allow.'];
        yield 'a role including itself' => [$clerk, static fn (array $spec): array => ['includes' => ['acme.role.clerk']] + $spec, 'roles/clerk.yaml: spec.includes.0: A role does not include itself.'];
        yield 'roles including each other' => ['roles/viewer.yaml', static fn (array $spec): array => ['includes' => ['acme.role.clerk']] + $spec, 'roles/clerk.yaml: spec.includes: The roles include each other in a circle: acme.role.clerk → acme.role.viewer → acme.role.clerk.'];
        yield 'two roles with one name' => ['roles/viewer.yaml', static fn (array $spec): array => ['name' => 'ROLE_SHOP_CLERK'] + $spec, 'roles/viewer.yaml: spec.name: Same as in roles/clerk.yaml.'];

        $navigation = 'navigation/shop.yaml';
        /** @param list<array<string, string>> $items */
        $items = static fn (array $items): \Closure => static function (array $spec) use ($items): array {
            $sections = self::map($spec['sections'] ?? null);
            $sections[0] = ['items' => $items] + self::map($sections[0] ?? null);
            $spec['sections'] = $sections;

            return $spec;
        };
        yield 'an item of two kinds' => [$navigation, $items([['object' => 'acme.category', 'form' => 'acme.catalogue']]), 'navigation/shop.yaml: spec.sections.0.items.0: Object must have at most 1 properties, 2 found'];
        yield 'an item on no object' => [$navigation, $items([['object' => 'acme.order']]), 'navigation/shop.yaml: spec.sections.0.items.0.object: No object of the package has the id "acme.order".'];
        yield 'an item on no form' => [$navigation, $items([['form' => 'acme.order_entry']]), 'navigation/shop.yaml: spec.sections.0.items.0.form: No form of the package has the id "acme.order_entry".'];
        yield 'an item on a form view' => [$navigation, $items([['view' => 'acme.product.form.main']]), 'navigation/shop.yaml: spec.sections.0.items.0.view: "acme.product.form.main" is a form view: a section lists records, through a grid view.'];
        yield 'an item on no dashboard' => [$navigation, $items([['dashboard' => 'acme.dashboard.sales']]), 'navigation/shop.yaml: spec.sections.0.items.0.dashboard: No dashboard of the package has the id "acme.dashboard.sales".'];
        yield 'an item twice' => [$navigation, $items([['object' => 'acme.category'], ['object' => 'acme.category']]), 'navigation/shop.yaml: spec.sections.0.items.1.object: Already in the navigation, at spec.sections.0.items.0.object.'];
        yield 'two sections with one name' => [$navigation, static function (array $spec): array {
            $sections = self::map($spec['sections'] ?? null);
            $sections[1] = ['id' => 'acme.navigation.more', 'name' => 'catalogue', 'label' => 'More', 'items' => [['object' => 'acme.product']]];
            $spec['sections'] = $sections;

            return $spec;
        }, 'navigation/shop.yaml: spec.sections.1.name: Another section has the name "catalogue".'];
        yield 'a hidden object in a section' => [$navigation, static fn (array $spec): array => ['hidden' => ['acme.category']] + $spec, 'navigation/shop.yaml: spec.hidden.0: The object is in a section, at spec.sections.0.items.1.object: it can\'t be hidden as well.'];

        $overview = 'dashboards/overview.yaml';
        $tiles = static fn (array $tile): \Closure => $definition(static fn (array $definition): array => ['tiles' => [$tile + ['type' => 'number', 'label' => 'Products', 'object' => 'acme.product']]] + $definition);
        yield 'a dashboard at the address of the page creating one' => [$overview, static fn (array $spec): array => ['name' => 'new'] + $spec, 'dashboards/overview.yaml: spec.name: The data must not match schema'];
        yield 'a dashboard without tiles' => [$overview, $definition(static fn (array $definition): array => ['tiles' => []] + $definition), 'dashboards/overview.yaml: spec.definition.tiles: Array should have at least 1 items, 0 found'];
        yield 'a tile naming its object by name' => [$overview, $tiles(['object' => 'product']), 'dashboards/overview.yaml: spec.definition.tiles.0.object: The string should match pattern: ^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'];
        yield 'a tile on no object' => [$overview, $tiles(['object' => 'acme.order']), 'dashboards/overview.yaml: spec.definition.tiles.0.object: No object of the package has the id "acme.order".'];
        yield 'a dashboard seen by no role' => [$overview, $definition(static fn (array $definition): array => ['roles' => ['acme.role.manager']] + $definition), 'dashboards/overview.yaml: spec.definition.roles.0: No role of the package has the id "acme.role.manager".'];
        $filter = static fn (array $filter): \Closure => $definition(static fn (array $definition): array => ['filters' => [$filter + ['name' => 'category', 'type' => 'record', 'label' => 'Category', 'object' => 'acme.category', 'fields' => ['acme.product' => 'category']]]] + $definition);
        yield 'a filter on the records of no object' => [$overview, $filter(['object' => 'acme.order']), 'dashboards/overview.yaml: spec.definition.filters.0.object: No object of the package has the id "acme.order".'];
        yield 'a filter on a field of no object' => [$overview, $filter(['fields' => ['acme.order' => 'category']]), 'dashboards/overview.yaml: spec.definition.filters.0.fields.acme.order: No object of the package has the id "acme.order".'];
    }

    /**
     * Each role including every earlier one: no circle, and more paths between them than could
     * ever be walked. Each role is visited once.
     */
    public function testManyRolesIncludingEachOtherAreCheckedInLinearTime(): void
    {
        $package = self::fixture();
        $roles = [];
        for ($i = 0; $i < 60; ++$i) {
            $roles[] = new Document(DocumentKind::Role, 'acme.role.r'.$i, [
                'name' => 'ROLE_R'.$i,
                'label' => 'R'.$i,
                'includes' => array_map(static fn (int $j): string => 'acme.role.r'.$j, range(0, $i - 1)),
            ], \sprintf('roles/r%d.yaml', $i));
        }
        $roles[0] = new Document(DocumentKind::Role, 'acme.role.r0', ['name' => 'ROLE_R0', 'label' => 'R0', 'includes' => ['acme.role.r59']], 'roles/r0.yaml');

        $started = hrtime(true);
        $problems = array_map(strval(...), self::checker()->check(new Package($package->manifest, [...$package->documents, ...$roles], $package->directory)));

        self::assertLessThan(5_000_000_000, hrtime(true) - $started, 'Seconds, not ages.');
        $circles = array_values(array_filter($problems, static fn (string $problem): bool => str_contains($problem, 'in a circle')));
        self::assertNotSame([], $circles, 'r0 includes r59, which includes r0.');
    }

    public function testAPackageHasOneNavigation(): void
    {
        $package = self::fixture();
        $navigation = array_values(array_filter($package->documents, static fn (Document $document): bool => 'navigation/shop.yaml' === $document->path))[0];
        $second = new Document($navigation->kind, 'acme.navigation.more', $navigation->spec, 'navigation/more.yaml');

        $problems = array_map(strval(...), self::checker()->check(new Package($package->manifest, [...$package->documents, $second], $package->directory)));

        self::assertContains('navigation/more.yaml: kind: Same as in navigation/shop.yaml.', $problems, implode("\n", $problems));
    }

    public function testADocumentBreakingItsSchemaIsNotCheckedFurther(): void
    {
        $package = self::fixture();
        $documents = array_map(
            static fn (Document $document): Document => 'objects/product.yaml' === $document->path ? new Document($document->kind, $document->id, ['fields' => 'none'] + $document->spec, $document->path) : $document,
            $package->documents,
        );

        $problems = array_map(strval(...), self::checker()->check(new Package($package->manifest, $documents, $package->directory)));

        // The schema says what is wrong; the references into the broken object are then unknown.
        self::assertContains('objects/product.yaml: spec.fields: The data (string) must match the type: array', $problems, implode("\n", $problems));
        self::assertContains('forms/catalogue.yaml: spec.definition.sections.0.object: Must be the id of an object of the package, "acme.product" is none.', $problems);
    }

    public static function fixture(): Package
    {
        return (new PackageDirectory(new DocumentCodec()))->read(self::FIXTURE);
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function spec(array $spec): array
    {
        $keyed = [];
        foreach ($spec as $key => $value) {
            self::assertIsString($key);
            $keyed[$key] = $value;
        }

        return $keyed;
    }

    private static function checker(): PackageChecker
    {
        return new PackageChecker(new SchemaValidator(), new FieldTypeCatalog(), new SeedRecords());
    }
}
