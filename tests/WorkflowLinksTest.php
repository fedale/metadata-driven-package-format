<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Tests;

use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\WorkflowLinks;
use PHPUnit\Framework\TestCase;

final class WorkflowLinksTest extends TestCase
{
    /**
     * At any depth; the package's own objects before those it requires, an id and an unknown name
     * as written.
     */
    public function testNamesBecomeIds(): void
    {
        $notify = static fn (string $object): array => ['type' => 'notify', 'link' => ['object' => $object, 'id' => '1']];
        $steps = static fn (string $deal, string $region, string $local): array => [
            $notify($deal),
            ['type' => 'if', 'branches' => [['steps' => [$notify($region)]]]],
            ['type' => 'iterator', 'steps' => [$notify($local), $notify('acme.deal')]],
            ['type' => 'refuse', 'message' => 'deal'],
        ];
        $package = new Package(new Document(DocumentKind::Package, 'acme/crm', [], 'package.yaml'), [
            new Document(DocumentKind::Object, 'acme.deal', ['name' => 'deal'], 'objects/deal.yaml'),
            new Document(DocumentKind::Workflow, 'acme.workflow.tell', ['name' => 'Tell', 'definition' => ['steps' => $steps('deal', 'region', 'task')]], 'workflows/tell.yaml'),
        ]);

        $workflow = WorkflowLinks::toIds($package, ['region' => 'geo.region', 'deal' => 'geo.deal'])->documentsOf(DocumentKind::Workflow)[0];

        self::assertSame(['name' => 'Tell', 'definition' => ['steps' => $steps('acme.deal', 'geo.region', 'task')]], $workflow->spec);
    }
}
