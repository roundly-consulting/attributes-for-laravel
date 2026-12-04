<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Attributes\DataTransferObjects\AttributeDefinitionData;
use RoundlyConsulting\Attributes\Enums\AttributeType;
use RoundlyConsulting\Attributes\Enums\UniqueScope;
use RoundlyConsulting\Attributes\Exceptions\InvalidAttributeValueException;
use RoundlyConsulting\Attributes\Facades\Attributes;
use RoundlyConsulting\Attributes\Http\Resources\AttributeRevisionResource;
use RoundlyConsulting\Attributes\Models\Attribute;
use RoundlyConsulting\Attributes\Models\AttributeRevision;
use RoundlyConsulting\Attributes\Support\UniqueIndex;
use RoundlyConsulting\Attributes\Support\UniqueScopeKey;
use RoundlyConsulting\Attributes\Tests\Models\Product;
use RoundlyConsulting\Attributes\Tests\Models\Team;
use RoundlyConsulting\Attributes\Tests\Models\User;

/*
 * The contract fixtures the Rust twin (attributes-for-rust-laravel) copies byte-identical: the
 * SQLite schema, the typed storage form of every attribute type, the unique-index hashes, PHP
 * ciphertexts under a fixed key, validation messages, error messages, and the stored rows and
 * revisions of a fixed scenario. Run with ATTRIBUTES_WRITE_CONTRACT=1 to rewrite them. Only SQLite
 * with bigint keys produces them.
 */

const ATTRIBUTES_CONTRACT_KEY = 'base64:AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

function attributesContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('ATTRIBUTES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function attributesContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * A PHP value as the fixtures write it: its kind and a JSON form the Rust side rebuilds.
 *
 * @return array{kind: string, value: mixed}
 */
function attributesContractValue(mixed $value): array
{
    return match (true) {
        $value === null => ['kind' => 'null', 'value' => null],
        is_bool($value) => ['kind' => 'bool', 'value' => $value],
        is_int($value) => ['kind' => 'int', 'value' => $value],
        is_float($value) => ['kind' => 'float', 'value' => $value],
        is_array($value) => ['kind' => 'array', 'value' => $value],
        $value instanceof DateTimeInterface => ['kind' => 'datetime', 'value' => Carbon::instance($value)->utc()->toIso8601String()],
        default => ['kind' => 'string', 'value' => (string) $value],
    };
}

/**
 * The message of the exception `$call` throws.
 */
function attributesContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

function attributesContractUseKey(): void
{
    config()->set('app.key', ATTRIBUTES_CONTRACT_KEY);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || config('attributes.key_type') !== 'bigint') {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['attributes', 'attribute_revisions'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    attributesContract('schema.sqlite.json', attributesContractJson($tables));
});

it('matches the casts contract fixture', function (): void {
    $inputs = [
        null, true, false, 0, 5, -5, 42, PHP_INT_MAX, 5.0, 5.5, -0.5, 0.1, 0.1 + 0.2, 1.0E+25, 1.0E-7, 1 / 3,
        123456789.12345678, 0.0001, 100000000000000.0, 1.0E+15,
        '', ' ', '5', ' 5 ', '+5', '-5', '-0', '05', '5.0', '5.5', '1e3', '.5', 'abc', '12abc',
        'true', 'false', 'on', 'off', 'yes', 'no', '1', '0', 'TRUE',
        '2026-03-04', '2026-03-04 05:06:07', '2026-03-04T05:06:07+02:00', '2026-03-04T05:06:07Z', '2026-03-04T05:06:07.250Z',
        'héllo / "wörld"',
        [], [1, 2, 3], ['a' => 1, 'b' => [true, null]], [2.0, 1.5], ['x' => 'a/b', 'ü' => 'ñ'], [0 => 'a', 1 => 'b'], [1 => 'a'],
        Carbon::parse('2026-03-04 05:06:07', 'UTC'),
        Carbon::parse('2026-03-04 05:06:07', 'Europe/Bratislava'),
    ];

    $writes = [];

    foreach ($inputs as $input) {
        $row = ['input' => attributesContractValue($input), 'inferred' => AttributeType::forValue($input)->value, 'stored' => []];

        foreach (AttributeType::cases() as $type) {
            if ($input === null) {
                continue;
            }

            try {
                $row['stored'][$type->value] = ['ok' => $type->toStorage($input)];
            } catch (InvalidAttributeValueException $e) {
                $row['stored'][$type->value] = ['error' => $e->getMessage()];
            }
        }

        $writes[] = $row;
    }

    $stored = [
        'string' => ['', 'abc', '5', 'héllo'],
        'integer' => ['5', '-5', '0', '12abc', 'abc', ' 7', '1e3', '9223372036854775807'],
        'float' => ['5.5', '5', '-0.5', '1.0E+25', '0.30000000000000004', 'abc', '2.5x'],
        'boolean' => ['1', '0', 'true', '', 'yes'],
        'array' => ['[1,2,3]', '{"a":1,"b":[true,null]}', '[]', '{}', '{"0":"a","1":"b"}', '"text"', 'not json', '[2.0,1.5]', '{"x":"a\/b"}'],
        'datetime' => ['2026-03-04T05:06:07+00:00', '2026-03-04T05:06:07+02:00', '2026-03-04'],
    ];

    $reads = [];

    foreach ($stored as $type => $values) {
        foreach ($values as $value) {
            $read = AttributeType::from($type)->fromStorage($value);
            $reads[] = ['type' => $type, 'stored' => $value, 'read' => attributesContractValue($read)];
        }
    }

    attributesContract('casts.json', attributesContractJson(['writes' => $writes, 'reads' => $reads]));
});

it('matches the unique index contract fixture', function (): void {
    attributesContractUseKey();
    Relation::morphMap(['team' => Team::class, 'product' => Product::class]);

    $team = new Team;
    $team->id = 3;
    $team->exists = true;

    $scopes = [
        'int' => fn (): int => 5,
        'string' => fn (): string => 'acme',
        'model' => fn (): Model => $team,
    ];

    $scopeKeys = [];

    foreach ($scopes as $label => $scope) {
        $definition = new AttributeDefinitionData('code', AttributeType::String_, unique: UniqueScope::Scope, uniqueScope: $scope);
        $scopeKeys[$label] = UniqueScopeKey::for($definition, new Product);
    }

    $cases = [];

    foreach ([UniqueScope::Owner, UniqueScope::Global_, UniqueScope::Scope, UniqueScope::None] as $unique) {
        foreach ([false, true] as $encrypted) {
            foreach (['ABC-1', '', 'ü:1:'] as $plain) {
                $definition = new AttributeDefinitionData('sku', AttributeType::String_, unique: $unique, encrypted: $encrypted);
                $scopeKey = $unique === UniqueScope::Scope ? $scopeKeys['model'] : null;

                $cases[] = [
                    'name' => 'sku',
                    'unique' => $unique->value,
                    'encrypted' => $encrypted,
                    'owner_type' => 'product',
                    'plain' => $plain,
                    'scope_key' => $scopeKey,
                    'hash' => UniqueIndex::for($definition, 'product', $plain, $scopeKey),
                ];
            }
        }
    }

    $nullValue = UniqueIndex::for(new AttributeDefinitionData('sku', AttributeType::String_, unique: UniqueScope::Global_), 'product', null);
    $noScope = UniqueIndex::for(new AttributeDefinitionData('sku', AttributeType::String_, unique: UniqueScope::Scope), 'product', 'x');

    attributesContract('unique.json', attributesContractJson([
        'app_key' => ATTRIBUTES_CONTRACT_KEY,
        'scope_keys' => $scopeKeys,
        'cases' => $cases,
        'null_value' => $nullValue,
        'scope_without_key' => $noScope,
    ]));
});

it('matches the encrypted values contract fixture', function (): void {
    $encrypter = new Encrypter(base64_decode(substr(ATTRIBUTES_CONTRACT_KEY, 7)), 'AES-256-CBC');

    $values = [
        'string' => 'sk_live_secret',
        'integer' => 42,
        'float' => 2.5,
        'boolean' => true,
        'array' => ['a' => 1, 'b' => ['x', 'y']],
        'datetime' => Carbon::parse('2026-03-04 05:06:07', 'UTC'),
    ];

    // A ciphertext is random, so a rewrite keeps the committed ones (re-checked to open to the
    // same plain text) and only encrypts what the fixture lacks.
    $path = __DIR__.'/../Fixtures/contract/encrypted.json';
    $committed = [];

    if (is_file($path)) {
        /** @var array{cases: list<array{type: string, plain: string, ciphertext: string}>} $fixture */
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixture['cases'] as $case) {
            $committed[$case['type']] = $case;
        }
    }

    $cases = [];

    foreach ($values as $type => $value) {
        $plain = AttributeType::from($type)->toStorage($value);
        $ciphertext = ($committed[$type]['plain'] ?? null) === $plain
            ? $committed[$type]['ciphertext']
            : $encrypter->encryptString($plain);

        expect($encrypter->decryptString($ciphertext))->toBe($plain);

        $cases[] = [
            'type' => $type,
            'plain' => $plain,
            'ciphertext' => $ciphertext,
            'read' => attributesContractValue(AttributeType::from($type)->fromStorage($plain)),
        ];
    }

    attributesContract('encrypted.json', attributesContractJson(['app_key' => ATTRIBUTES_CONTRACT_KEY, 'cases' => $cases]));
});

it('matches the validation contract fixture', function (): void {
    $single = [
        ['type' => 'integer', 'rules' => [], 'value' => 'abc'],
        ['type' => 'integer', 'rules' => [], 'value' => 5.5],
        ['type' => 'integer', 'rules' => [], 'value' => '5'],
        ['type' => 'integer', 'rules' => ['min:1', 'max:5'], 'value' => 9],
        ['type' => 'integer', 'rules' => ['min:1', 'max:5'], 'value' => 0],
        ['type' => 'integer', 'rules' => ['min:1', 'max:5'], 'value' => 3],
        ['type' => 'float', 'rules' => [], 'value' => 'x'],
        ['type' => 'float', 'rules' => ['between:0,1'], 'value' => 1.5],
        ['type' => 'boolean', 'rules' => [], 'value' => 'yes'],
        ['type' => 'boolean', 'rules' => [], 'value' => '1'],
        ['type' => 'boolean', 'rules' => [], 'value' => 2],
        ['type' => 'string', 'rules' => [], 'value' => 5],
        ['type' => 'string', 'rules' => ['max:3'], 'value' => 'abcd'],
        ['type' => 'string', 'rules' => ['min:3'], 'value' => 'ab'],
        ['type' => 'string', 'rules' => ['in:red,green'], 'value' => 'blue'],
        ['type' => 'string', 'rules' => ['email'], 'value' => 'nope'],
        ['type' => 'array', 'rules' => [], 'value' => 'x'],
        ['type' => 'array', 'rules' => ['max:2'], 'value' => [1, 2, 3]],
        ['type' => 'datetime', 'rules' => [], 'value' => 'not a date'],
        ['type' => 'datetime', 'rules' => [], 'value' => '2026-03-04'],
    ];

    $singleCases = [];

    foreach ($single as $case) {
        Attributes::flush()->define(new AttributeDefinitionData('rating_value', AttributeType::from($case['type']), $case['rules']));

        try {
            Attributes::validate('rating_value', $case['value']);
            $outcome = ['valid' => true];
        } catch (InvalidAttributeValueException $e) {
            $outcome = ['message' => $e->getMessage(), 'messages' => $e->messages()];
        }

        $singleCases[] = [...$case, 'value' => attributesContractValue($case['value']), ...$outcome];
    }

    $definitions = [
        ['name' => 'type', 'type' => 'string', 'rules' => ['in:physical,digital']],
        ['name' => 'weight', 'type' => 'float', 'rules' => ['required_if:type,physical']],
        ['name' => 'min_price', 'type' => 'integer', 'rules' => []],
        ['name' => 'price', 'type' => 'integer', 'rules' => ['gte:min_price']],
        ['name' => 'tags', 'type' => 'array', 'rules' => ['max:2']],
    ];

    $sets = [
        ['type' => 'physical', 'price' => 10, 'min_price' => 5],
        ['type' => 'physical', 'weight' => 1.5, 'price' => 3, 'min_price' => 5],
        ['type' => 'digital', 'price' => 'abc', 'tags' => [1, 2, 3]],
        ['type' => 'other', 'weight' => null],
        ['type' => 'digital', 'free_form' => 'anything'],
    ];

    Attributes::flush();

    foreach ($definitions as $definition) {
        Attributes::define(new AttributeDefinitionData($definition['name'], AttributeType::from($definition['type']), $definition['rules']));
    }

    $setCases = [];

    foreach ($sets as $set) {
        try {
            Attributes::validateSet(new Product, $set);
            $outcome = ['valid' => true];
        } catch (InvalidAttributeValueException $e) {
            $outcome = ['message' => $e->getMessage(), 'attribute' => $e->attributeName, 'messages' => $e->messages()];
        }

        $setCases[] = ['values' => array_map(attributesContractValue(...), $set), ...$outcome];
    }

    attributesContract('validation.json', attributesContractJson([
        'single' => $singleCases,
        'set' => ['definitions' => $definitions, 'cases' => $setCases],
    ]));
});

it('matches the scenario contract fixture', function (): void {
    Carbon::setTestNow('2026-10-01 12:00:00');
    Relation::morphMap(['product' => Product::class, 'user' => User::class]);
    config()->set('attributes.history.enabled', true);
    config()->set('attributes.history.actor.enabled', true);

    Attributes::flush()->defineMany(
        new AttributeDefinitionData('rating', AttributeType::Integer, ['min:1', 'max:5']),
        new AttributeDefinitionData('price', AttributeType::Float_),
        new AttributeDefinitionData('sku', AttributeType::String_, unique: UniqueScope::Global_),
        new AttributeDefinitionData('token', AttributeType::String_, encrypted: true),
        new AttributeDefinitionData('launched', AttributeType::DateTime),
        new AttributeDefinitionData('retries', AttributeType::Integer, default: 3),
        new AttributeDefinitionData('required_note', AttributeType::String_, required: true),
    );

    $ada = User::query()->create(['name' => 'ada']);
    $first = Product::query()->create();
    $second = Product::query()->create();
    $productBase = (int) $first->getKey();
    $userBase = (int) $ada->getKey();

    Attributes::for($first)->by($ada)->set('rating', '4', ['source' => 'import']);
    Attributes::for($first)->set('rating', 5);
    Attributes::for($first)->setMany(['price' => '9.90', 'sku' => 'ABC-1', 'token' => 'sk_live_secret', 'launched' => '2026-03-04T05:06:07+02:00']);
    Attributes::for($first)->meta('color', ['hex' => '#f00']);
    Attributes::for($first)->set('tags', ['a', 'b']);
    Attributes::for($first)->set('flag', true);
    Attributes::for($first)->forget('flag');

    Attributes::for($second)->sync(['sku' => 'ABC-2', 'price' => 1]);
    Attributes::for($second)->sync(['price' => 2.0]);

    $errors = [
        'unknown' => attributesContractError(function () use ($first): void {
            config()->set('attributes.strict', true);

            try {
                Attributes::for($first)->set('nope', 1);
            } finally {
                config()->set('attributes.strict', false);
            }
        }),
        'duplicate' => attributesContractError(fn () => Attributes::for($second)->set('sku', 'ABC-1')),
        'invalid_type' => attributesContractError(fn () => Attributes::for($second)->set('rating', 'abc')),
        'invalid_rule' => attributesContractError(fn () => Attributes::for($second)->set('rating', 9)),
        'missing_required' => attributesContractError(fn () => $first->validateAttributes()),
        'invalid_cast' => attributesContractError(fn () => Attributes::for($second)->set('launched', 'not a date')),
    ];

    $rows = Attribute::query()->withTrashed()->orderBy('owner_id')->orderBy('name')->get()->map(
        static fn (Attribute $attribute): array => [
            'owner_type' => $attribute->owner_type,
            'owner' => (int) $attribute->owner_id - $productBase + 1,
            'name' => $attribute->name,
            'value' => $attribute->is_encrypted ? '<ciphertext>' : $attribute->getRawOriginal('value'),
            'value_type' => $attribute->value_type,
            'is_encrypted' => $attribute->is_encrypted,
            'unique_hash' => $attribute->unique_hash,
            'meta' => $attribute->meta?->all(),
            'trashed' => $attribute->trashed(),
        ],
    )->all();

    $revisions = AttributeRevision::query()->orderBy('id')->get();
    $revisionBase = (int) $revisions->first()?->getKey();

    $rendered = $revisions->map(static function (AttributeRevision $revision) use ($revisionBase, $productBase, $userBase): array {
        $resource = new AttributeRevisionResource($revision)->resolve(Request::create('/'));
        $resource['id'] = (int) $resource['id'] - $revisionBase + 1;

        foreach (['old_value', 'new_value'] as $column) {
            if ($revision->name === 'token' && $resource[$column] !== null) {
                $resource[$column] = '<ciphertext>';
            }
        }

        if (is_array($resource['actor'])) {
            $resource['actor']['id'] = (int) $resource['actor']['id'] - $userBase + 1;
        }

        return ['owner' => (int) $revision->owner_id - $productBase + 1, ...$resource];
    })->all();

    $reads = [];

    foreach (['rating', 'price', 'sku', 'token', 'launched', 'retries', 'color', 'tags', 'flag'] as $name) {
        $reads[$name] = attributesContractValue(Attributes::for($first->fresh() ?? $first)->get($name));
    }

    attributesContract('scenario.json', attributesContractJson([
        'rows' => $rows,
        'revisions' => $rendered,
        'reads' => $reads,
        'errors' => $errors,
    ]));
});
