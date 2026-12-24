<?php

declare(strict_types=1);

namespace Fedale\PackageFormat;

/**
 * The object a workflow's notify step links to (`link: { object, id }`): its id, as any other
 * reference, since 2.12. Before, a package could only write its name in the workspace, which is
 * still read: a name has no dot, an id always has one.
 */
final class WorkflowLinks
{
    /**
     * Whether a link's object is written as an id, not as a name.
     */
    public static function isId(string $object): bool
    {
        return str_contains($object, '.');
    }

    /**
     * The package with the links written by name turned into ids: a name of one of its own
     * objects, else of those given. A name neither has stays as written.
     *
     * @param array<string, string> $objectIds object name => id, of the packages it requires
     */
    public static function toIds(Package $package, array $objectIds = []): Package
    {
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            if (\is_string($object->spec['name'] ?? null)) {
                $objectIds[$object->spec['name']] = $object->id;
            }
        }
        $documents = [];
        foreach ($package->documents as $document) {
            $definition = $document->spec['definition'] ?? null;
            if (DocumentKind::Workflow === $document->kind && \is_array($definition) && \is_array($definition['steps'] ?? null)) {
                $steps = self::steps($definition['steps'], $objectIds);
                if ($steps !== $definition['steps']) {
                    $definition['steps'] = $steps;
                    $document = new Document($document->kind, $document->id, array_replace($document->spec, ['definition' => $definition]), $document->path);
                }
            }
            $documents[] = $document;
        }

        return new Package($package->manifest, $documents, $package->directory, $package->files);
    }

    /**
     * @param array<mixed>          $steps
     * @param array<string, string> $objectIds
     *
     * @return array<mixed>
     */
    private static function steps(array $steps, array $objectIds): array
    {
        foreach ($steps as $i => $step) {
            if (!\is_array($step)) {
                continue;
            }
            if (\is_array($step['link'] ?? null) && \is_string($step['link']['object'] ?? null)) {
                $step['link']['object'] = $objectIds[$step['link']['object']] ?? $step['link']['object'];
            }
            if (\is_array($step['branches'] ?? null)) {
                foreach ($step['branches'] as $b => $branch) {
                    if (\is_array($branch) && \is_array($branch['steps'] ?? null)) {
                        $branch['steps'] = self::steps($branch['steps'], $objectIds);
                        $step['branches'][$b] = $branch;
                    }
                }
            }
            if (\is_array($step['steps'] ?? null)) {
                $step['steps'] = self::steps($step['steps'], $objectIds);
            }
            $steps[$i] = $step;
        }

        return $steps;
    }
}
