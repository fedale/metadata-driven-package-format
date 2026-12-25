<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\Versions;

use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;

/**
 * The ids of a package's objects, fields, forms, sections and dashboards by their names: a translation key names
 * them, and is compared by ids, so that a renamed field keeps its translations.
 *
 * @internal used by ItemStates
 */
final class PackageIds
{
    /**
     * @param array<string, string>                $objects    object name => id
     * @param array<string, array<string, string>> $fields     object name => field name => id
     * @param array<string, string>                $forms      form name => id
     * @param array<string, string>                $sections   navigation section name => id
     * @param array<string, string>                $dashboards dashboard name => id
     */
    private function __construct(
        private readonly array $objects,
        private readonly array $fields,
        private readonly array $forms,
        private readonly array $sections = [],
        private readonly array $dashboards = [],
    ) {
    }

    public static function of(Package $package): self
    {
        $objects = [];
        $fields = [];
        foreach ($package->documentsOf(DocumentKind::Object) as $object) {
            $name = \is_string($object->spec['name'] ?? null) ? $object->spec['name'] : '';
            $objects[$name] = $object->id;
            foreach (\is_array($object->spec['fields'] ?? null) ? $object->spec['fields'] : [] as $field) {
                if (\is_array($field) && \is_string($field['name'] ?? null) && \is_string($field['id'] ?? null)) {
                    $fields[$name][$field['name']] = $field['id'];
                }
            }
        }
        $forms = [];
        foreach ($package->documentsOf(DocumentKind::Form) as $form) {
            if (\is_string($form->spec['name'] ?? null)) {
                $forms[$form->spec['name']] = $form->id;
            }
        }

        $sections = [];
        foreach ($package->documentsOf(DocumentKind::Navigation) as $navigation) {
            foreach (\is_array($navigation->spec['sections'] ?? null) ? $navigation->spec['sections'] : [] as $section) {
                if (\is_array($section) && \is_string($section['name'] ?? null) && \is_string($section['id'] ?? null)) {
                    $sections[$section['name']] = $section['id'];
                }
            }
        }

        $dashboards = [];
        foreach ($package->documentsOf(DocumentKind::Dashboard) as $dashboard) {
            if (\is_string($dashboard->spec['name'] ?? null)) {
                $dashboards[$dashboard->spec['name']] = $dashboard->id;
            }
        }

        return new self($objects, $fields, $forms, $sections, $dashboards);
    }

    /**
     * A translation key with its names turned into ids ("field.product.name" becomes
     * "field|acme.product|acme.product.name"); a name the package does not know stays.
     */
    public function translationKey(string $key): string
    {
        $parts = explode('.', $key);
        $kind = $parts[0];
        if (\in_array($kind, ['object', 'field', 'inverse', 'message', 'option'], true) && isset($parts[1])) {
            $object = $parts[1];
            $parts[1] = $this->objects[$object] ?? $object;
            if ('object' !== $kind && isset($parts[2])) {
                $parts[2] = $this->fields[$object][$parts[2]] ?? $parts[2];
            }
        } elseif (\in_array($kind, ['form', 'section', 'description', 'service'], true) && isset($parts[1])) {
            $parts[1] = $this->forms[$parts[1]] ?? $parts[1];
        } elseif ('navigation' === $kind && isset($parts[1])) {
            $parts[1] = $this->sections[$parts[1]] ?? $parts[1];
        } elseif ('dashboard' === $kind && isset($parts[1])) {
            $parts[1] = $this->dashboards[$parts[1]] ?? $parts[1];
        }

        return implode('|', $parts);
    }
}
