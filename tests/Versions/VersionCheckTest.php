<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Tests\Versions;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\PackageDirectory;
use Fedale\PackageFormat\Versions\ItemState;
use Fedale\PackageFormat\Versions\ItemStates;
use Fedale\PackageFormat\Versions\VersionCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a version's number fits what it changed, item by item, against an earlier version.
 */
final class VersionCheckTest extends TestCase
{
    private const string FIXTURE = __DIR__.'/../Fixtures/shop';

    /**
     * @param \Closure(list<array<string, mixed>>): list<array<string, mixed>> $change   the new fields of objects/product.yaml
     * @param list<string>                                                     $expected
     */
    #[DataProvider('changes')]
    public function testANumberMustFitTheChanges(\Closure $change, string $to, array $expected): void
    {
        $base = self::fixture();
        $next = self::withProduct($base, $change);

        self::assertSame($expected, self::problems($base, $next, '1.0.0', $to));
    }

    /**
     * @return iterable<string, array{\Closure(list<array<string, mixed>>): list<array<string, mixed>>, string, list<string>}>
     */
    public static function changes(): iterable
    {
        $same = self::same(...);
        $relabel = self::relabel(...);
        $add = self::add(...);
        $setting = self::setting(...);
        $remove = self::remove(...);
        $rename = self::rename(...);

        yield 'nothing, a patch' => [$same, '1.0.1', []];
        yield 'a label, a patch' => [$relabel, '1.0.1', []];
        yield 'an added field, a patch' => [$add, '1.0.1', ['objects/product.yaml: field acme.product.notes: an addition needs a new minor version, 1.0.1 is not one.']];
        yield 'an added field, a minor' => [$add, '1.1.0', []];
        yield 'a setting, a patch' => [$setting, '1.0.1', ['objects/product.yaml: field acme.product.name: a change of settings needs a new minor version, 1.0.1 is not one.']];
        yield 'a setting, a minor' => [$setting, '1.1.0', []];
        yield 'a removed field, a minor' => [$remove, '1.1.0', ['objects/product.yaml: field acme.product.photo: a removal needs a new major version, 1.1.0 is not one.']];
        yield 'a renamed field, a minor' => [$rename, '1.1.0', ['objects/product.yaml: field acme.product.name: a rename needs a new major version, 1.1.0 is not one.']];
        yield 'a renamed field, a major' => [$rename, '2.0.0', []];
        yield 'a removed field, a major' => [$remove, '2.0.0', []];
    }

    public function testMigrationStepsNeedAMajorVersion(): void
    {
        $base = self::fixture();

        self::assertSame(
            ['package.yaml: spec.migrations: migration steps need a new major version, 1.1.0 is not one.'],
            VersionCheck::problems(self::states($base), self::states($base), '1.0.0', '1.1.0', true),
        );
    }

    public function testATranslationComesAndGoesInAPatch(): void
    {
        $base = self::fixture();
        $without = new Package($base->manifest, array_values(array_filter($base->documents, static fn (Document $document): bool => DocumentKind::Translations !== $document->kind)), $base->directory);

        self::assertSame([], self::problems($base, $without, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($without, $base, '1.0.0', '1.0.1'));
    }

    /**
     * A workflow: its description in a patch, its definition in a minor, its name in a major
     * (the workflows calling it name it); added in a minor, removed in a major.
     */
    public function testAWorkflowsChangesFitTheirNumber(): void
    {
        $base = self::fixture();
        $described = self::withWorkflow($base, static fn (array $spec): array => ['description' => 'Restocks.'] + $spec);
        $changed = self::withWorkflow($base, static fn (array $spec): array => ['definition' => ['trigger' => ['on' => 'manual', 'object' => 'acme.product', 'label' => 'Restock'], 'steps' => [['key' => 'a', 'type' => 'refuse', 'message' => 'No.']]]] + $spec);
        $renamed = self::withWorkflow($base, static fn (array $spec): array => ['name' => 'Restock now'] + $spec);
        $without = new Package($base->manifest, array_values(array_filter($base->documents, static fn (Document $document): bool => 'workflows/restock.yaml' !== $document->path)), $base->directory);

        self::assertSame([], self::problems($base, $described, '1.0.0', '1.0.1'));
        self::assertSame(['workflows/restock.yaml: workflow acme.workflow.restock: a change of definition needs a new minor version, 1.0.1 is not one.'], self::problems($base, $changed, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($base, $changed, '1.0.0', '1.1.0'));
        self::assertSame(['workflows/restock.yaml: workflow acme.workflow.restock: a rename needs a new major version, 1.1.0 is not one.'], self::problems($base, $renamed, '1.0.0', '1.1.0'));
        self::assertSame(['workflows/restock.yaml: workflow acme.workflow.restock: a removal needs a new major version, 1.1.0 is not one.'], self::problems($base, $without, '1.0.0', '1.1.0'));
        self::assertSame(['workflows/restock.yaml: workflow acme.workflow.restock: an addition needs a new minor version, 1.0.1 is not one.'], self::problems($without, $base, '1.0.0', '1.0.1'));
        // Its keys in another order: the same definition.
        $reordered = self::withWorkflow($base, static fn (array $spec): array => ['definition' => array_reverse(\is_array($spec['definition']) ? $spec['definition'] : [], true)] + $spec);
        self::assertSame([], self::problems($base, $reordered, '1.0.0', '1.0.1'));
    }

    /**
     * A notify's link by its object's name, as before 2.12, or by its id: the same link, unless
     * the name is of no object of the package.
     */
    public function testALinkByNameIsTheLinkById(): void
    {
        $linked = static fn (string $object): Package => self::withWorkflow(self::fixture(), static fn (array $spec): array => ['definition' => ['trigger' => ['on' => 'manual', 'object' => 'acme.product'], 'steps' => [['key' => 'tell', 'type' => 'notify', 'link' => ['object' => $object, 'id' => '1']]]]] + $spec);
        $changed = ['workflows/restock.yaml: workflow acme.workflow.restock: a change of definition needs a new minor version, 1.0.1 is not one.'];

        self::assertSame([], self::problems($linked('product'), $linked('acme.product'), '1.0.0', '1.0.1'));
        self::assertSame($changed, self::problems($linked('product'), $linked('acme.tag'), '1.0.0', '1.0.1'));
        self::assertSame($changed, self::problems($linked('order'), $linked('acme.product'), '1.0.0', '1.0.1'));
    }

    /**
     * A role: its label and description in a patch, its rights in a minor, its name in a major
     * (its members hold it by name); added in a minor, removed in a major. Its rights are sets.
     */
    public function testARolesChangesFitTheirNumber(): void
    {
        $base = self::fixture();
        $clerk = static fn (\Closure $change): Package => self::withDocument($base, 'roles/clerk.yaml', $change);
        $relabelled = $clerk(static fn (array $spec): array => ['label' => 'Clerk', 'description' => 'Keeps the catalogue.'] + $spec);
        $widened = $clerk(static fn (array $spec): array => ['records' => [['object' => 'acme.category', 'actions' => ['read', 'update']]]] + $spec);
        $renamed = $clerk(static fn (array $spec): array => ['name' => 'ROLE_SHOP_STAFF'] + $spec);
        $reordered = $clerk(static fn (array $spec): array => ['records' => [['object' => 'acme.tag', 'actions' => ['create', 'read']], ['object' => 'acme.product', 'actions' => ['delete', 'update', 'create', 'read']]]] + $spec);
        $without = new Package($base->manifest, array_values(array_filter($base->documents, static fn (Document $document): bool => 'roles/clerk.yaml' !== $document->path)), $base->directory);

        self::assertSame([], self::problems($base, $relabelled, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($base, $reordered, '1.0.0', '1.0.1'), 'The same rights in another order.');
        self::assertSame(['roles/clerk.yaml: role acme.role.clerk: a change of rights needs a new minor version, 1.0.1 is not one.'], self::problems($base, $widened, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($base, $widened, '1.0.0', '1.1.0'));
        self::assertSame(['roles/clerk.yaml: role acme.role.clerk: a rename needs a new major version, 1.1.0 is not one.'], self::problems($base, $renamed, '1.0.0', '1.1.0'));
        self::assertSame(['roles/clerk.yaml: role acme.role.clerk: a removal needs a new major version, 1.1.0 is not one.'], self::problems($base, $without, '1.0.0', '1.1.0'));
        self::assertSame(['roles/clerk.yaml: role acme.role.clerk: an addition needs a new minor version, 1.0.1 is not one.'], self::problems($without, $base, '1.0.0', '1.0.1'));
    }

    /**
     * As a form: what it shows changes in a patch, one more needs a minor, one less a major.
     */
    public function testADashboardChangesAsAForm(): void
    {
        $base = self::fixture();
        $path = 'dashboards/overview.yaml';
        $changed = self::withDocument($base, $path, static fn (array $spec): array => ['name' => 'glance', 'definition' => ['label' => 'Glance'] + (\is_array($spec['definition']) ? $spec['definition'] : [])] + $spec);
        self::assertSame([], self::problems($base, $changed, '1.0.0', '1.0.1'));

        $without = new Package($base->manifest, array_values(array_filter($base->documents, static fn (Document $document): bool => DocumentKind::Dashboard !== $document->kind)));
        self::assertContains($path.': dashboard acme.dashboard.overview: a removal needs a new major version, 1.1.0 is not one.', self::problems($base, $without, '1.0.0', '1.1.0'));
        self::assertContains($path.': dashboard acme.dashboard.overview: an addition needs a new minor version, 1.0.1 is not one.', self::problems($without, $base, '1.0.0', '1.0.1'));

        self::assertArrayHasKey('translation:it:dashboard|acme.dashboard.overview|tile|products', self::states($base), 'A dashboard\'s translations name it by id: renamed, they follow.');
        $reordered = self::withDocument($base, $path, static fn (array $spec): array => ['definition' => array_reverse(\is_array($spec['definition']) ? $spec['definition'] : [], true)] + $spec);
        self::assertTrue(self::states($base)['dashboard:acme.dashboard.overview']->equals(self::states($reordered)['dashboard:acme.dashboard.overview']));
    }

    /**
     * The navigation is only shown: its sections come, go and change in a patch.
     */
    public function testTheNavigationChangesInAPatch(): void
    {
        $base = self::fixture();
        $changed = self::withDocument($base, 'navigation/shop.yaml', static fn (array $spec): array => ['sections' => [
            ['id' => 'acme.navigation.products', 'name' => 'products', 'label' => 'Products', 'items' => [['object' => 'acme.product']]],
            ['id' => 'acme.navigation.catalogue', 'name' => 'catalogue', 'label' => 'The catalogue', 'items' => [['object' => 'acme.category']]],
        ], 'hidden' => []] + $spec);
        $without = new Package($base->manifest, array_values(array_filter($base->documents, static fn (Document $document): bool => DocumentKind::Navigation !== $document->kind)), $base->directory);

        self::assertSame([], self::problems($base, $changed, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($base, $without, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($without, $base, '1.0.0', '1.0.1'));
        $catalogue = self::states($changed)['section:acme.navigation.catalogue']->value;
        self::assertIsArray($catalogue);
        self::assertSame(1, $catalogue['position'] ?? null, 'Its order is part of it.');
        self::assertArrayHasKey('translation:it:navigation|acme.navigation.catalogue', self::states($base), 'A section\'s translations name it by id: renamed, they stay its own.');
    }

    /**
     * Every table pointing at an object holds keys of its type: changing it is a major change. A
     * key left out (a version written before 2.4) is a UUID one.
     */
    public function testAChangeOfKeyNeedsAMajorVersion(): void
    {
        $base = self::fixture();
        $keyed = static fn (string $key): Package => new Package($base->manifest, array_map(
            static fn (Document $document): Document => 'objects/product.yaml' === $document->path ? new Document($document->kind, $document->id, ['key' => $key] + $document->spec, $document->path) : $document,
            $base->documents,
        ), $base->directory);

        self::assertSame([], self::problems($base, $keyed('uuid'), '1.0.0', '1.0.1'));
        self::assertSame(['objects/product.yaml: object acme.product: a change of key needs a new major version, 1.1.0 is not one.'], self::problems($base, $keyed('integer'), '1.0.0', '1.1.0'));
        self::assertSame([], self::problems($base, $keyed('integer'), '1.0.0', '2.0.0'));
    }

    /**
     * A field's restriction, added, lifted or changed, needs a minor version: it changes who
     * reads or writes the field. A role's fields are its rights: a minor too.
     */
    public function testARestrictionNeedsAMinorVersion(): void
    {
        $base = self::fixture();
        $restricted = static fn (?string $restriction): Package => self::withProduct($base, static fn (array $fields): array => array_map(
            static fn (array $field): array => 'acme.product.seats' === $field['id'] ? array_filter(['restricted' => $restriction] + $field, static fn (mixed $value): bool => null !== $value) : $field,
            $fields,
        ));
        $lifted = $restricted(null);
        $read = $restricted('read');
        $withRead = self::withDocument($read, 'roles/clerk.yaml', static fn (array $spec): array => ['fields' => [['field' => 'acme.product.seats', 'actions' => ['write', 'read']]]] + $spec);
        $reordered = self::withDocument($read, 'roles/clerk.yaml', static fn (array $spec): array => ['fields' => [['field' => 'acme.product.seats', 'actions' => ['read', 'write']]]] + $spec);

        self::assertSame([], self::problems($base, $restricted('write'), '1.0.0', '1.0.1'), 'Written out the same.');
        self::assertSame(['objects/product.yaml: field acme.product.seats: a change of restricted needs a new minor version, 1.0.1 is not one.'], self::problems($base, $lifted, '1.0.0', '1.0.1'));
        self::assertSame(['objects/product.yaml: field acme.product.seats: a change of restricted needs a new minor version, 1.0.1 is not one.'], self::problems($lifted, $base, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($base, $read, '1.0.0', '1.1.0'));
        self::assertSame(['roles/clerk.yaml: role acme.role.clerk: a change of rights needs a new minor version, 1.0.1 is not one.'], self::problems($read, $withRead, '1.0.0', '1.0.1'));
        self::assertSame([], self::problems($withRead, $reordered, '1.0.0', '1.0.1'), 'The same actions in another order.');
    }

    /**
     * A setting written with its default value is the same item as one leaving it out.
     */
    public function testADefaultWrittenOutIsNoChange(): void
    {
        $base = self::fixture();
        $next = self::withProduct($base, self::defaultsWrittenOut(...));

        self::assertSame([], self::problems($base, $next, '1.0.0', '1.0.1'));
    }

    /**
     * PostgreSQL's jsonb, where metadata-driven keeps the version installed, orders a map's keys
     * its own way: an option written {value, label} reads back {label, value}. The same settings,
     * the same form.
     */
    public function testTheOrderOfAMapsKeysIsNoChange(): void
    {
        $settings = ['options' => [['value' => 'new', 'label' => 'New'], ['value' => 'used', 'label' => 'Used']]];
        $withOptions = static fn (array $settings): Package => self::withProduct(self::fixture(), static fn (array $fields): array => [
            ...$fields,
            ['id' => 'acme.product.condition', 'name' => 'condition', 'type' => 'select', 'label' => 'Condition', 'settings' => $settings],
        ]);
        $base = $withOptions($settings);
        $readBack = $withOptions(self::asStored($settings));

        self::assertSame([], self::problems($base, $readBack, '1.0.0', '1.0.1'));
        self::assertTrue(self::states($base)['field:acme.product.condition']->equals(self::states($readBack)['field:acme.product.condition']));

        // The order of a list is part of it: the options are shown in it.
        $moved = $withOptions(['options' => array_reverse($settings['options'])]);
        self::assertSame(['objects/product.yaml: field acme.product.condition: a change of settings needs a new minor version, 1.0.1 is not one.'], self::problems($base, $moved, '1.0.0', '1.0.1'));

        $form = self::fixture()->documentsOf(DocumentKind::Form)[0];
        $stored = self::withDocument(self::fixture(), $form->path, static fn (array $spec): array => ['definition' => self::asStored(\is_array($spec['definition']) ? $spec['definition'] : [])] + $spec);
        $key = 'form:'.$form->id;
        self::assertTrue(self::states(self::fixture())[$key]->equals(self::states($stored)[$key]));
        // Compared so, but kept as its author wrote it: an upgrade writes it out.
        self::assertSame($form->spec['definition'], self::definition(self::states(self::fixture())[$key]));
    }

    private static function definition(ItemState $state): mixed
    {
        self::assertIsArray($state->value);

        return $state->value['definition'] ?? null;
    }

    /**
     * A value as jsonb gives it back: the shorter keys first, then in byte order.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function asStored(array $value): array
    {
        $value = array_map(static fn (mixed $item): mixed => \is_array($item) ? self::asStored($item) : $item, $value);
        if (!array_is_list($value)) {
            uksort($value, static fn (int|string $a, int|string $b): int => [\strlen((string) $a), (string) $a] <=> [\strlen((string) $b), (string) $b]);
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function problems(Package $base, Package $next, string $from, string $to): array
    {
        return VersionCheck::problems(self::states($base), self::states($next), $from, $to, false);
    }

    /**
     * @return array<string, ItemState>
     */
    private static function states(Package $package): array
    {
        return (new ItemStates(new FieldTypeCatalog()))->of($package);
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private static function withDocument(Package $package, string $path, \Closure $change): Package
    {
        return new Package($package->manifest, array_map(
            static fn (Document $document): Document => $path === $document->path ? new Document($document->kind, $document->id, $change($document->spec), $document->path) : $document,
            $package->documents,
        ), $package->directory);
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $change the new spec of workflows/restock.yaml
     */
    private static function withWorkflow(Package $package, \Closure $change): Package
    {
        return new Package($package->manifest, array_map(
            static fn (Document $document): Document => 'workflows/restock.yaml' === $document->path ? new Document($document->kind, $document->id, $change($document->spec), $document->path) : $document,
            $package->documents,
        ), $package->directory);
    }

    /**
     * @param \Closure(list<array<string, mixed>>): list<array<string, mixed>> $change
     */
    private static function withProduct(Package $package, \Closure $change): Package
    {
        return new Package($package->manifest, array_map(static function (Document $document) use ($change): Document {
            if ('objects/product.yaml' !== $document->path) {
                return $document;
            }
            $fields = [];
            foreach (\is_array($document->spec['fields'] ?? null) ? $document->spec['fields'] : [] as $field) {
                if (\is_array($field)) {
                    $fields[] = array_combine(array_map(strval(...), array_keys($field)), array_values($field));
                }
            }

            return new Document($document->kind, $document->id, ['fields' => $change($fields)] + $document->spec, $document->path);
        }, $package->documents), $package->directory);
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function same(array $fields): array
    {
        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function relabel(array $fields): array
    {
        $fields[0]['label'] = 'Title';

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function add(array $fields): array
    {
        $fields[] = ['id' => 'acme.product.notes', 'name' => 'notes', 'type' => 'text', 'label' => 'Notes'];

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function setting(array $fields): array
    {
        $fields[0]['settings'] = ['maxLength' => 80];

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function remove(array $fields): array
    {
        array_pop($fields);

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function rename(array $fields): array
    {
        $fields[0]['name'] = 'title';

        return $fields;
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function defaultsWrittenOut(array $fields): array
    {
        $fields[0]['settings'] = ['maxLength' => 255, 'multiline' => false];

        return $fields;
    }

    private static function fixture(): Package
    {
        return (new PackageDirectory(new DocumentCodec()))->read(self::FIXTURE);
    }
}
