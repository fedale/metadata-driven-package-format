# fedale/metadata-driven-package-format

The package format of [metadata-driven](../metadata-driven): what a package looks like, and the
tools to read, check, pack and list one. metadata-driven installs and upgrades packages with it;
the package catalog checks them with it on publish.

It is data only: a package holds objects, forms, views, translations, seeds, workflows, roles,
dashboards and a navigation, never code.

Until 1.2 this library was `fedale/metadata-driven-template-format`, namespace
`Fedale\TemplateFormat`, and packages were called templates. 2.0 is the same library under its new
name: see [Format v2](#format-v2).

## What it gives you

| Class | What it does |
|---|---|
| `PackageDirectory` | Reads a package from a directory into a `Package` |
| `Archive` | Packs a package as a reproducible `.tar.gz`, and unpacks one safely (no absolute paths, no `..`, no links, size limits) |
| `PackageChecker` | The structural checks: every document against its JSON schema, unique ids, references, seeds, files. Returns a list of `Problem` |
| `DocumentCodec` | A document's YAML envelope (`format`, `kind`, `id`, `spec`) |
| `RepositoryIndex`, `IndexEntry` | The index of a package repository (`metadata-driven/index/v1`): versions, archive URLs, checksums, signatures, yanked versions |
| `Signature` | Ed25519 signatures of index entries (libsodium) |
| `SeedRecords` | The records of a seed, inline or from a CSV file |
| `FieldTypes\FieldTypeCatalog` | The field types of format v1 and their settings, so settings are checked without metadata-driven |
| `Constraint` | A version constraint of `spec.requires`: `^1.2`, `~1.2` or an exact `1.2.3` |
| `Versions\ItemStates`, `Versions\VersionCheck` | A package's items (each object, field, view, form, workflow, role, dashboard, navigation section, translation) in a form that compares equal when they mean the same, and whether a version's number fits what it changed against an earlier version: a patch changes labels, layouts, forms, dashboards, translations, a workflow's description, a role's label and description, and the navigation; a minor adds and changes settings, a field's restriction, a workflow's definition and a role's rights; removals, renames (a workflow's and a role's too: they are called and held by their name) and migration steps need a major |

The schemas live in `src/Resources/schema/v2/`, the field types in
`src/Resources/field-types.v1.json`. Since 2.8 a field may be a `formula`: its `expression` (a text in
metadata-driven's formula language, `{price} * {quantity}`), the type it `returns` (`number`,
`text`, `boolean`, `date`) and the `decimals` of a number. The format checks the settings' shape;
metadata-driven checks the formula against the object's fields when the package is installed, and
a package's seeds hold no value for it (it is computed). Since 2.9 a field may be a `rollup`, computed from the related
records: its `source` (`<object>.<relation field>` pointing at its object, or a many-to-many field
of its own), its `function` (`count`, `sum`, `avg`, `min`, `max`), the `field` it reads, its
conditions (`where`, one a line: `status = open`), the type it `returns` (`number`, `date`) and the
`decimals` of a number; checked against the metadata by metadata-driven, like a formula.

### Problems in another language

A `Problem`'s `message` is English. Since 2.7 its `text` holds the same as a `Text`: a key, the
English with `%name%` placeholders, and the parameters, so that an application can show it in its
own language and fall back to the English. A text that has no key, a schema violation's (the
JSON Schema validator writes it), has a null `text`. `FieldTypeCatalog::problems()` gives the
problems of a field's settings as texts; `check()` gives them in English, as before.

```php
foreach ($problems as $problem) {
    $text = $problem->text;
    // e.g. no_file, 'No file "%file%" in the package.', ['file' => 'seeds/products.csv']
    $shown = null === $text ? $problem->message : $translator->translate($text->key, $text->text, $text->parameters);
}
```

The key and the English are literal strings at every `new Text(...)` in `src/`: an application
can read them from there to check that it translates every one.

```php
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\PackageChecker;
use Fedale\PackageFormat\PackageDirectory;
use Fedale\PackageFormat\SchemaValidator;
use Fedale\PackageFormat\SeedRecords;

$package = (new PackageDirectory(new DocumentCodec()))->read('/srv/packages/shop');
$problems = (new PackageChecker(new SchemaValidator(), new FieldTypeCatalog(), new SeedRecords()))->check($package);
```

### Packages requiring packages

A package may require others, with a constraint each:

```yaml
spec:
  requires:
    format: metadata-driven/v2
    acme/places: ^1.0
```

It then references their objects and fields by id, as its own (a relation's `target`, a form's
`object` and `via`, a seed's references by the key of the required seed), and only references
them: its ids differ from theirs, its views and seeds are of its own objects. Check it with the
required packages, as installed or published:

```php
$problems = $checker->check($people, [$places]);   // acme/places in a version ^1.0 allows
```

A requirement not given is a problem: the references to it cannot be checked.

Checking a new version's number against the previous one:

```php
use Fedale\PackageFormat\Versions\ItemStates;
use Fedale\PackageFormat\Versions\VersionCheck;

$states = new ItemStates(new FieldTypeCatalog());
$problems = VersionCheck::problems($states->of($previous), $states->of($next), '1.2.0', '1.3.0', migrates: false);
// e.g. "objects/product.yaml: field acme.product.photo: a removal needs a new major version, 1.3.0 is not one."
```

Seed records are not compared: a version that only changes records fits any number.

### Keys

Since 2.4, an object may say the type of its records' id, its key: `uuid` (made by
metadata-driven, the default when left out) or `integer` (numbered by the database). A version
changing an object's key needs a new major version, as a rename does: every table pointing at the
object holds keys of its type. A key left out and `uuid` are the same.

```yaml
format: metadata-driven/v2
kind: Object
id: acme.ticket
spec:
  name: ticket
  label: Ticket
  plural: Tickets
  key: integer
  fields: []
```

### Time, color and code fields

Since 2.6, a field may be of type `time` (a time of day, setting `seconds`; a seed writes
`14:30`), `color` (`#rrggbb`, no settings), `country`, `language` or `currency` (an ISO code:
`IT`, `it`, `EUR`; settings `preferred`, the codes listed first, and `default`). The checker
doesn't know the ISO lists: whether a code exists is metadata-driven's to check, at install. An
instance on an earlier version refuses the package, naming the type it doesn't know.

### Tags fields

Since 2.5, a field may be of type `tags`: a short list of free text labels on a record, stored
as one JSON array. Its settings are `options` (the labels the form suggests, a list of strings),
`restrict` (only those are allowed), `max` (the most labels, 1 to 100) and `maxLength` (the
longest label, 1 to 100 characters, 50 by default). A seed gives its value as a YAML list, or in
a CSV file as the labels separated by `|`. An instance on an earlier version refuses the package,
naming the type it doesn't know.

```yaml
format: metadata-driven/v2
kind: Object
id: acme.ticket
spec:
  name: ticket
  label: Ticket
  plural: Tickets
  fields:
    - { id: acme.ticket.labels, name: labels, label: Labels, type: tags, settings: { options: [urgent, later], max: 5 } }
```

### Workflows

Since 2.3, a package may carry workflows (`workflows/<name>.yaml`, kind `Workflow`): its name,
its description, and its definition as metadata-driven takes it, the objects of its trigger and
steps, and the workflow each `run_workflow` step calls, given as ids (fields by name, within
their object). The checker resolves those ids, in the package and the packages it requires; the
rest of the definition is metadata-driven's to check. The platform's events are not allowed:
they are the system admin's. metadata-driven installs a package's workflows as drafts.

Since 2.12, the object a `notify` step links to is an id too, resolved by the checker:
`link: { object: acme.product, id: '{{ $trigger.record.id }}' }`. Before, it could only be the
object's name (`product`), which is still read, and not checked. Between two versions, the name of
one of the package's objects and its id are the same link; `WorkflowLinks::toIds()` turns the names
into ids. An application before 2.12 refuses a package with an id there: it takes it for a name.

```yaml
format: metadata-driven/v2
kind: Workflow
id: acme.workflow.restock
spec:
  name: Restock
  definition:
    trigger: { on: updated, object: acme.product, when: after, fields: [seats] }
    steps:
      - { key: empty, type: filter, when: { field: $trigger.record.seats, op: eq, value: 0 } }
      - { key: tag, type: create_record, object: acme.tag, values: { name: 'restock {{ $trigger.record.sku }}' } }
```

### Roles

Since 2.10, a package may carry roles (`roles/<name>.yaml`, kind `Role`): what each may do with
the records of objects (`read`, `create`, `update`, `delete`), the manual workflows it may run,
and the roles it includes, as ids, of the package or of the packages it requires. Its name is the
role's in the workspace: `ROLE_` and capitals. A package's role gives rights on data and
workflows only, never the administration of a workspace (its model, members, roles, settings):
the schema has no way to name it. The checker resolves the ids, refuses an object listed twice, a
workflow that isn't manual (only those have a run permission), and roles including each other in
a circle.

```yaml
format: metadata-driven/v2
kind: Role
id: acme.role.clerk
spec:
  name: ROLE_SHOP_CLERK
  label: Shop clerk
  records:
    - { object: acme.product, actions: [read, create, update, delete] }
    - { object: acme.tag, actions: [read, create] }
  workflows: [acme.workflow.discontinue]
  includes: [acme.role.viewer]
```

### Restricted fields

Since 2.11, a field may be **restricted** beyond its object's rights, as metadata-driven restricts
it: `restricted: write` (everyone reading the records reads it, only a holder of its write
permission writes it) or `restricted: read` (only a holder of its read permission reads it, and of
both writes it). A Role gives those permissions under `fields`, as ids, of the package or of the
packages it requires:

```yaml
# objects/employee.yaml
fields:
  - { id: acme.employee.salary, name: salary, type: number, label: Salary, restricted: read }
# roles/payroll.yaml
spec:
  name: ROLE_PAYROLL
  label: Payroll
  records:
    - { object: acme.employee, actions: [read, update] }
  fields:
    - { field: acme.employee.salary, actions: [read, write] }
```

The checker refuses a computed field (`formula`, `rollup`) restricted for writing (nobody writes
it), the object's label field restricted for reading (it names the records wherever a relation
points at them), and in a role a field listed twice, one that isn't restricted, or reading one
restricted for writing only (there is no read permission). What only metadata-driven can tell
(a required field without a default, a label field reading the field through a formula) is
checked there, at install. A restriction added, lifted or changed needs a minor version, as a
role's fields do: they change who reads or writes the field. An application before 2.11 refuses
the package.

### Navigation

Since 2.10, a package may carry one navigation (`navigation/<name>.yaml`, kind `Navigation`): the
sections it adds to a workspace's home page, in order, each with an id, a name (its translations
go under `navigation.<name>`), a label and its items: an object (its records), a form (to fill
in), a grid view or (since 2.13) a dashboard, as ids, of the package or of the packages it requires. `hidden` lists objects
of the package nobody opens on their own (a junction, a lookup list), left out of the home page.
The checker resolves the ids and refuses an item twice, a form view, and a hidden object that is
in a section.

```yaml
format: metadata-driven/v2
kind: Navigation
id: acme.navigation
spec:
  sections:
    - id: acme.navigation.catalogue
      name: catalogue
      label: Catalogue
      items:
        - { view: acme.product.grid.main }
        - { object: acme.category }
        - { form: acme.catalogue }
  hidden: [acme.tag]
```

### Dashboards

Since 2.13, a package may carry dashboards (`dashboards/<name>.yaml`, kind `Dashboard`): its name
(its address in a workspace, `/d/<name>`; its translations go under `dashboard.<name>`) and its
definition as metadata-driven takes it, with the object of each tile and of each filter, the
objects a filter's `fields` are of, and the `roles` that see it given as ids, of the package or of
the packages it requires. Fields are named by name, within their object. The checker resolves the
ids; the rest of the definition is metadata-driven's to check, at install. A section of the
navigation lists one as `{ dashboard: acme.dashboard.overview }`. Quote a date in a filter's
value (`'2026-01-31'`): YAML reads it as a number otherwise.

```yaml
format: metadata-driven/v2
kind: Dashboard
id: acme.dashboard.overview
spec:
  name: overview
  definition:
    label: The shop at a glance
    roles: [acme.role.viewer]
    filters:
      - { name: category, type: record, label: Category, object: acme.category, fields: { acme.product: category } }
    tiles:
      - { type: number, label: Products, object: acme.product }
      - { type: table, label: By category, object: acme.product, group_by: category.title, values: [count, sum.seats] }
```

Between two versions a dashboard is as a form: changed in a patch, added in a minor, removed in a
major.

All three are additive: the format stays `metadata-driven/v2`, and an application that doesn't know
the kinds refuses the package.

What only metadata-driven can tell (a form that does not fit its objects, a value that does not
fit its field) is checked there, at install.

## Format v2

Format v2 (`format: metadata-driven/v2`) renames what said "template" in v1:

| v1 | v2 |
|---|---|
| the manifest `template.yaml`, of kind `Template` | `package.yaml`, of kind `Package` |
| a view's `template` (its HTML layout or its grid YAML) | its `source` |
| `requires: { format: metadata-driven/v1 }` | `requires: { format: metadata-driven/v2 }` |

Everything else is the same. **v1 is still read**: `PackageDirectory` takes `template.yaml` when
there is no `package.yaml`, and `DocumentCodec` reads a v1 document as its v2 equivalent, so
nothing past the reader sees v1. Everything is written in v2.

The index (`metadata-driven/index/v1`) lists the packages under `packages`. Each version says the
package format it is written in (`requires.format`; none means v1): `RepositoryIndex::latest()`
picks among the versions of a format this library reads, v1 or v2.

## Requirements

PHP 8.4 with `sodium` and `zlib`; `symfony/yaml` and `opis/json-schema`. Nothing else: no
framework, no database.

## Development

```bash
composer install
composer qa    # php-cs-fixer (dry run), PHPStan at level max, PHPUnit
```

The format is documented in metadata-driven's `docs/templates.md`.
