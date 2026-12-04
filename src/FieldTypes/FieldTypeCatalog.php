<?php

declare(strict_types=1);

namespace Fedale\PackageFormat\FieldTypes;

use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\Text;

/**
 * The field types the format knows, and the settings of each, from field-types.v1.json.
 *
 * The format checks a package's settings with it, without metadata-driven: the catalog can refuse a
 * broken package on publish. In a package, settings are partial (what is left out takes its
 * default), and a setting naming an object or a field holds the id of an item of the package.
 */
final class FieldTypeCatalog
{
    private const string FILE = __DIR__.'/../Resources/field-types.v1.json';

    /** The types whose value metadata-driven computes: nobody writes it, a seed holds none. */
    private const array COMPUTED = ['formula', 'rollup'];

    /** @var array<string, array<string, array<string, mixed>>> */
    private readonly array $types;

    public function __construct()
    {
        $decoded = json_decode((string) file_get_contents(self::FILE), true, flags: \JSON_THROW_ON_ERROR);
        $types = [];
        foreach (\is_array($decoded) ? $decoded : [] as $type => $settings) {
            // "$comment" documents the file.
            if (!\is_string($type) || str_starts_with($type, '$') || !\is_array($settings)) {
                continue;
            }
            $types[$type] = [];
            foreach ($settings as $key => $setting) {
                if (\is_string($key) && \is_array($setting)) {
                    $types[$type][$key] = self::stringKeys($setting);
                }
            }
        }
        $this->types = $types;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->types);
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /**
     * Whether metadata-driven computes the field's value (a formula, a rollup): nobody writes it.
     */
    public function isComputed(string $type): bool
    {
        return \in_array($type, self::COMPUTED, true);
    }

    /**
     * @return array<string, array<string, mixed>> each setting's description, by key
     */
    public function settings(string $type): array
    {
        return $this->types[$type] ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(string $type): array
    {
        return array_map(static fn (array $setting): mixed => $setting['default'] ?? null, $this->settings($type));
    }

    /**
     * Only the settings that differ from their default: what an export writes.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public function withoutDefaults(string $type, array $settings): array
    {
        $defaults = $this->defaults($type);

        return array_filter($settings, static fn (mixed $value, string $key): bool => !\array_key_exists($key, $defaults) || $defaults[$key] !== $value, \ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The problems of a field's settings, by setting key ("" for the field type itself). A
     * reference is checked to be an id here; whether it names an item of the package is the
     * PackageChecker's business (references()).
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, list<string>> in English (see problems())
     */
    public function check(string $type, array $settings): array
    {
        return array_map(static fn (array $texts): array => array_map(strval(...), $texts), $this->problems($type, $settings));
    }

    /**
     * The problems of check(), as texts an application may translate.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, list<Text>>
     */
    public function problems(string $type, array $settings): array
    {
        if (!$this->has($type)) {
            return ['' => [new Text('field_type_unknown', 'Unknown field type "%type%" (known: %known%).', ['type' => $type, 'known' => implode(', ', $this->names())])]];
        }

        $problems = [];
        $described = $this->settings($type);
        foreach (array_keys(array_diff_key($settings, $described)) as $key) {
            $problems[$key][] = [] === $described
                ? new Text('setting_unknown_none', 'Unknown setting: type "%type%" has no settings.', ['type' => $type])
                : new Text('setting_unknown', 'Unknown setting (type "%type%" has %settings%).', ['type' => $type, 'settings' => implode(', ', array_keys($described))]);
        }
        foreach ($described as $key => $setting) {
            $required = 'object' === $setting['kind'] && true !== ($setting['nullable'] ?? false);
            if (!\array_key_exists($key, $settings)) {
                if ($required) {
                    $problems[$key][] = new Text('setting_object_required', 'Required: the id of an object of the package.');
                }
                continue;
            }
            $message = self::problem($setting, $settings[$key]);
            if (null !== $message) {
                $problems[$key][] = $message;
            }
        }

        return $problems;
    }

    /**
     * The settings of a field that name other items, as given (null ones left out).
     *
     * @param array<string, mixed> $settings
     *
     * @return list<SettingReference>
     */
    public function references(string $type, array $settings): array
    {
        $references = [];
        foreach ($this->settings($type) as $key => $setting) {
            $value = $settings[$key] ?? null;
            $kind = ReferenceKind::tryFrom(\is_string($setting['kind'] ?? null) ? $setting['kind'] : '');
            if (null === $kind || !\is_string($value)) {
                continue;
            }
            $of = ReferenceKind::Field === $kind && \is_string($setting['of'] ?? null) ? FieldOwner::from($setting['of']) : null;
            $references[] = new SettingReference($key, $kind, $value, $of);
        }

        return $references;
    }

    /**
     * @param array<string, mixed> $setting
     */
    private static function problem(array $setting, mixed $value): ?Text
    {
        if (null === $value) {
            return true === ($setting['nullable'] ?? false) ? null : new Text('setting_null', 'Must not be null.');
        }

        return match ($setting['kind']) {
            'integer' => !\is_int($value) ? new Text('setting_not_integer', 'Must be an integer.') : self::outOfRange($setting, $value),
            'boolean' => \is_bool($value) ? null : new Text('setting_not_boolean', 'Must be true or false.'),
            'string' => \is_string($value) ? null : new Text('setting_not_string', 'Must be a string.'),
            'choice' => \in_array($value, self::choices($setting), true) ? null : new Text('one_of', 'Must be one of %values%.', ['values' => implode(', ', self::choices($setting))]),
            'object', 'field' => \is_string($value) && 1 === preg_match(Format::ID_PATTERN, $value)
                ? null
                : ('object' === $setting['kind'] ? new Text('setting_not_object_id', 'Must be the id of an object of the package.') : new Text('setting_not_field_id', 'Must be the id of a field of the package.')),
            'options' => self::optionsProblem($value),
            'strings' => self::stringsProblem($value),
            'transitions' => self::transitionsProblem($value),
            default => new Text('setting_kind_unknown', 'The catalog describes this setting with an unknown kind "%kind%".', ['kind' => \is_string($setting['kind']) ? $setting['kind'] : '?']),
        };
    }

    /**
     * @param array<string, mixed> $setting
     */
    private static function outOfRange(array $setting, int $value): ?Text
    {
        $min = \is_int($setting['min'] ?? null) ? $setting['min'] : null;
        $max = \is_int($setting['max'] ?? null) ? $setting['max'] : null;
        if ((null !== $min && $value < $min) || (null !== $max && $value > $max)) {
            return match (true) {
                null === $max => new Text('setting_below_min', 'Must be at least %min%.', ['min' => (int) $min]),
                null === $min => new Text('setting_above_max', 'Must be at most %max%.', ['max' => (int) $max]),
                default => new Text('setting_out_of_range', 'Must be between %min% and %max%.', ['min' => $min, 'max' => $max]),
            };
        }

        return null;
    }

    /**
     * @param array<string, mixed> $setting
     *
     * @return list<string>
     */
    private static function choices(array $setting): array
    {
        return \is_array($setting['choices'] ?? null) ? array_values(array_filter($setting['choices'], is_string(...))) : [];
    }

    /**
     * @param array<mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $map): array
    {
        return array_filter($map, is_string(...), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * A Status field's transitions: name, label, the states it leaves, the one it reaches, the
     * roles that may take it. Whether they name states of the field is the app's to check.
     */
    private static function transitionsProblem(mixed $value): ?Text
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return new Text('transitions_invalid', 'Must be a list of transitions, each with a name, a label, from, to and roles.');
        }
        $strings = static fn (mixed $list): bool => \is_array($list) && array_is_list($list) && [] === array_filter($list, static fn (mixed $item): bool => !\is_string($item));
        foreach ($value as $transition) {
            if (!\is_array($transition) || !\is_string($transition['name'] ?? null) || !\is_string($transition['label'] ?? null)
                || !$strings($transition['from'] ?? null) || !\is_string($transition['to'] ?? null) || !$strings($transition['roles'] ?? [])
                || [] !== array_diff_key($transition, ['name' => true, 'label' => true, 'from' => true, 'to' => true, 'roles' => true])) {
                return new Text('transition_invalid', 'Every transition is a map with a name, a label, from (a list of states), to (a state) and roles (a list), nothing else.');
            }
        }

        return null;
    }

    /**
     * A plain list of labels (the suggestions of a tags field). Whether they fit the field's
     * other settings (their length, no duplicates) is the app's to check.
     */
    private static function stringsProblem(mixed $value): ?Text
    {
        if (!\is_array($value) || !array_is_list($value) || [] !== array_filter($value, static fn (mixed $item): bool => !\is_string($item) || '' === $item)) {
            return new Text('strings_invalid', 'Must be a list of non-empty strings.');
        }

        return null;
    }

    private static function optionsProblem(mixed $value): ?Text
    {
        if (!\is_array($value) || !array_is_list($value)) {
            return new Text('options_invalid', 'Must be a list of options, each with a value and a label.');
        }
        foreach ($value as $option) {
            if (!\is_array($option) || !\is_string($option['value'] ?? null) || '' === $option['value'] || !\is_string($option['label'] ?? null)
                || [] !== array_diff_key($option, ['value' => true, 'label' => true])) {
                return new Text('option_invalid', 'Every option is a map with a value (a non-empty string) and a label, nothing else.');
            }
        }

        return null;
    }
}
