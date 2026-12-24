<?php

declare(strict_types=1);

namespace Tests\Unit\Validation;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request as ServerRequest;
use InvalidArgumentException;
use League\Uri\Http;
use Phenix\App;
use Phenix\Contracts\Arrayable;
use Phenix\Http\Requests\ClosureRequestHandler;
use Phenix\Http\Response;
use Phenix\Translation\Translator;
use Phenix\Util\Date as Dates;
use Phenix\Validation\Exceptions\InvalidCollectionDefinition;
use Phenix\Validation\Exceptions\InvalidData;
use Phenix\Validation\Exceptions\InvalidDictionaryDefinition;
use Phenix\Validation\Rules\Dates\Format;
use Phenix\Validation\Types\Arr;
use Phenix\Validation\Types\ArrList;
use Phenix\Validation\Types\Collection;
use Phenix\Validation\Types\Date;
use Phenix\Validation\Types\Dictionary;
use Phenix\Validation\Types\Floating;
use Phenix\Validation\Types\Integer;
use Phenix\Validation\Types\Str;
use Phenix\Validation\Validator;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Validation\Internal\NestedUserRequest;

use function Amp\ByteStream\buffer;

class ValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new App(__DIR__);
        $catalog = implode(DIRECTORY_SEPARATOR, [dirname(__DIR__, 2), 'fixtures', 'application', 'lang', 'en', 'validation.php']);
        $app->register(Translator::class, new Translator('en', 'en', [
            'en' => ['validation' => require $catalog],
        ]));
    }

    public function testAcceptsScalarData(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'name' => Str::required(),
        ]);
        $validator->setData([
            'name' => 'John',
            'last_name' => 'Doe',
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'name' => 'John',
        ], $validator->validated());
    }

    public function testAcceptsArrayableInput(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'name' => Str::required(),
        ]);
        $validator->setData(new class () implements Arrayable {
            public function toArray(): array
            {
                return [
                    'name' => 'John',
                    'last_name' => 'Doe',
                ];
            }
        });

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'name' => 'John',
        ], $validator->validated());
    }

    public function testReportsSuccessThroughFails(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'name' => Str::required(),
        ]);
        $validator->setData([
            'name' => 'John',
            'last_name' => 'Doe',
        ]);

        $this->assertFalse($validator->fails());
        $this->assertSame([
            'name' => 'John',
        ], $validator->validated());
    }

    public function testReturnsValidatedDataDirectly(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'name' => Str::required(),
        ]);
        $validator->setData([
            'name' => 'John',
        ]);

        $this->assertSame([
            'name' => 'John',
        ], $validator->validate());
    }

    public function testReportsInvalidScalarData(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'name' => Str::required(),
        ]);
        $validator->setData([
            'last_name' => 'Doe',
        ]);

        $this->assertFalse($validator->passes());

        $this->assertSame([
            'name' => ['The name field is required.'],
        ], $validator->failing());

        $this->assertSame([
            'name' => null,
        ], $validator->invalid());

        $this->expectException(InvalidData::class);

        $validator->validated();
    }

    public function testProjectsDeclaredDictionaryFields(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'customer' => Dictionary::required()->min(2)->define([
                'name' => Str::required()->min(3),
                'last_name' => Str::required()->min(3),
            ]),
        ]);

        $validator->setData([
            'customer' => [
                'name' => 'John',
                'last_name' => 'Doe',
                'address' => 'Spring street',
            ],
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'customer' => [
                'name' => 'John',
                'last_name' => 'Doe',
            ],
        ], $validator->validated());
    }

    /** @dataProvider invalidDictionaryDefinitions */
    public function testRejectsInvalidDictionaryDefinitions(array $definition): void
    {
        $this->expectException(InvalidDictionaryDefinition::class);

        $validator = new Validator();

        $validator->setRules([
            'customer' => Dictionary::required()->min(2)->define($definition),
        ]);
    }

    public function testReportsDictionaryAndChildErrors(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'customer' => Dictionary::required()->min(2)->define([
                'name' => Str::required()->min(3),
                'email' => Str::required()->min(12),
            ]),
        ]);

        $validator->setData([
            'customer' => [
                'name' => 'John',
                'last_name' => 'Doe',
                'email' => ['john.doe@mail.com'],
            ],
        ]);

        $this->assertFalse($validator->passes());

        $this->assertSame([
            'customer' => ['The customer field must be a dictionary.'],
            'customer.email' => ['The customer.email must be a string.'],
        ], $validator->failing());

        $this->assertSame([
            'customer' => [
                'email' => ['john.doe@mail.com'],
            ],
        ], $validator->invalid());
    }

    public function testProjectsDeclaredCollectionFields(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'customer' => Collection::required()->min(2)->define([
                'name' => Str::required()->min(3)->max(20),
            ]),
        ]);

        $validator->setData([
            'customer' => [
                [
                    'name' => 'John',
                    'last_name' => 'Doe',
                ],
                [
                    'name' => 'Bob',
                    'last_name' => 'Ross',
                ],
            ],
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'customer' => [
                [
                    'name' => 'John',
                ],
                [
                    'name' => 'Bob',
                ],
            ],
        ], $validator->validated());
    }

    /** @dataProvider invalidCollectionDefinitions */
    public function testRejectsInvalidCollectionDefinitions(array $definition): void
    {
        $this->expectException(InvalidCollectionDefinition::class);

        $validator = new Validator();

        $validator->setRules([
            'customer' => Collection::required()->min(2)->define($definition),
        ]);
    }

    public function testAcceptsLists(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'weekdays' => ArrList::required()->define(Str::required()),
        ]);

        $validator->setData([
            'weekdays' => ['monday', 'sunday'],
            'months' => ['january'],
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'weekdays' => ['monday', 'sunday'],
        ], $validator->validated());
    }

    public function testContinuesAfterFailure(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'customer' => Dictionary::required()->min(2)->define([
                'name' => Str::required()->min(3),
                'email' => Str::required()->min(12),
            ]),
            'date' => Str::required()->min(10),
            'merchant' => Str::required()->min(3),
        ]);

        $validator->setData([
            'customer' => [
                'name' => 'John Doe',
                'email' => 'john.doe@mail.com',
            ],
            'merchant' => 'My merchant',
        ]);

        $this->assertFalse($validator->passes());

        $this->assertSame([
            'date' => ['The date field is required.'],
        ], $validator->failing());

        $this->assertSame([
            'date' => null,
        ], $validator->invalid());

        $this->expectException(InvalidData::class);

        $validator->validated();
    }

    public function testStopsAtFirstFailure(): void
    {
        $validator = new Validator();
        $validator->stopOnFailure();

        $validator->setRules([
            'customer' => Dictionary::required()->min(2)->define([
                'name' => Str::required()->min(3),
                'email' => Str::required()->min(12),
            ]),
            'date' => Str::required()->min(10),
            'merchant' => Str::required()->min(3),
        ]);

        $validator->setData([
            'customer' => [
                'name' => 'John Doe',
                'email' => 'john.doe@mail.com',
            ],
            'merchant' => 'My merchant',
        ]);

        $this->assertFalse($validator->passes());

        $this->assertSame([
            'date' => ['The date field is required.'],
        ], $validator->failing());

        $this->assertSame([
            'date' => null,
        ], $validator->invalid());

        $this->expectException(InvalidData::class);

        $validator->validated();
    }

    public function testAcceptsNestedArrays(): void
    {
        $validator = new Validator();

        $validator->setRules([
            'customer' => Arr::required()->min(2)->define([
                'full_name' => Str::required()->min(8),
                'links' => ArrList::required()->min(2)->max(20)->define(Str::required()),
            ]),
        ]);

        $validator->setData([
            'customer' => [
                'full_name' => 'John Doe',
                'links' => [
                    'https://twitter.com/@Jhon.Doe',
                    'https://facebook.com/@Jhon.Doe',
                ],
            ],
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'customer' => [
                'full_name' => 'John Doe',
                'links' => [
                    'https://twitter.com/@Jhon.Doe',
                    'https://facebook.com/@Jhon.Doe',
                ],
            ],
        ], $validator->validated());
    }

    /** @dataProvider validOptionalData */
    public function testAcceptsOptionalData(array $data): void
    {
        $validator = new Validator();

        $validator->setRules([
            'full_name' => Str::required()->min(8),
            'address' => Str::optional()->min(10),
        ]);

        $validator->setData($data);

        $this->assertTrue($validator->passes());
    }

    /** @dataProvider invalidOptionalData */
    public function testRejectsInvalidOptionalData(array $data): void
    {
        $validator = new Validator();

        $validator->setRules([
            'full_name' => Str::required()->min(8),
            'address' => Str::optional()->min(10),
        ]);

        $validator->setData($data);

        $this->assertFalse($validator->passes());
    }

    /** @dataProvider validNullableData */
    public function testAcceptsNullableData(array $data): void
    {
        $validator = new Validator();

        $validator->setRules([
            'full_name' => Str::required()->min(8),
            'address' => Str::nullable()->min(10),
        ]);

        $validator->setData($data);

        $this->assertTrue($validator->passes());
        $this->assertSame($data, $validator->validated());
    }

    /** @dataProvider invalidNullableData */
    public function testRejectsInvalidNullableData(array $data): void
    {
        $validator = new Validator();

        $validator->setRules([
            'full_name' => Str::required()->min(8),
            'address' => Str::nullable()->min(10),
        ]);

        $validator->setData($data);

        $this->assertFalse($validator->passes());
    }

    /** @dataProvider relatedDates */
    public function testComparesRelatedDates(array $data, bool $expected): void
    {
        $validator = new Validator();

        $validator->setRules([
            'departure_date' => Date::required()->equalToday(),
            'return_date' => Date::required()->equalTo('departure_date'),
        ]);

        $validator->setData($data);

        $this->assertSame($expected, $validator->passes());
    }

    /** @dataProvider relatedDatesInDictionary */
    public function testComparesRelatedDatesInDictionary(array $data, bool $expected): void
    {
        $validator = new Validator();

        $validator->setRules([
            'dates' => Dictionary::required()->size(2)->define([
                'departure_date' => Date::required()->equalToday(),
                'return_date' => Date::required()->equalTo('departure_date'),
            ]),
        ]);

        $validator->setData($data);

        $this->assertSame($expected, $validator->passes());
    }

    /** @dataProvider relatedDatesInCollection */
    public function testComparesRelatedDatesInCollection(array $data, bool $expected): void
    {
        $validator = new Validator();

        $validator->setRules([
            'flies' => Collection::required()->max(2)->define([
                'departure_date' => Date::required()->equalToday(),
                'return_date' => Date::required()->equalTo('departure_date'),
            ]),
        ]);

        $validator->setData($data);

        $this->assertSame($expected, $validator->passes());
    }

    public function testMissingOptionalCollectionAndExplicitNullAreHandled(): void
    {
        $validator = new Validator(['nullable' => null], [
            'optional' => Collection::optional()->define(['name' => Str::required()]),
            'nullable' => Collection::nullable()->define(['name' => Str::required()]),
        ]);

        $this->assertSame(['nullable' => null], $validator->validate());
        $this->assertTrue($validator->setData(['optional' => 'invalid', 'nullable' => null])->fails());
        $this->assertSame(['optional'], array_keys($validator->failing()));
    }

    public function testDefinitionsProjectDeclaredFieldsAndOmitAbsentOptionalFields(): void
    {
        $validator = new Validator([
            'user' => ['name' => 'John', 'extra' => true],
            'items' => [
                ['details' => ['name' => 'Jane', 'extra' => true]],
                ['details' => ['name' => 'Ana']],
            ],
        ], [
            'user' => Arr::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
            'nickname' => Str::optional(),
            'items' => Collection::required()->define([
                'details' => Dictionary::required()->define([
                    'name' => Str::required(),
                    'nickname' => Str::optional(),
                ]),
            ]),
        ]);

        $this->assertTrue($validator->passes());
        $this->assertSame([
            'user' => ['name' => 'John'],
            'items' => [
                ['details' => ['name' => 'Jane']],
                ['details' => ['name' => 'Ana']],
            ],
        ], $validator->validated());
    }

    public function testContainersWithoutDefinitionsReturnTheirValidatedValue(): void
    {
        $input = ['arr' => [1], 'list' => [2], 'dict' => ['x' => 3], 'items' => [['x' => 4]]];
        $validator = new Validator($input, [
            'arr' => Arr::required(),
            'list' => ArrList::required(),
            'dict' => Dictionary::required(),
            'items' => Collection::required(),
        ]);

        $this->assertSame($input, $validator->validate());
        $this->assertSame(['arr' => []], $validator->setRules(['arr' => Arr::required()->define([])])->validate());
    }

    public function testProjectionPreservesDescendantsRegardlessOfRuleOrder(): void
    {
        $input = [
            'user' => ['name' => 'Ana', 'extra' => true],
            'items' => [['details' => ['name' => 'Bob', 'extra' => true]]],
        ];
        $rules = [
            'user.name' => Str::required(),
            'items.0.details.name' => Str::required(),
            'user' => Arr::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
            'items' => Collection::required()->define([
                'details' => Arr::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
            ]),
        ];
        $expected = [
            'user' => ['name' => 'Ana'],
            'items' => [['details' => ['name' => 'Bob']]],
        ];

        $validator = new Validator($input, $rules);
        $this->assertSame($expected, $validator->validate());
        $this->assertSame(array_reverse($expected, true), $validator->setRules(array_reverse($rules, true))->validate());
    }

    public function testProjectionSupportsNumericRootKeys(): void
    {
        $validator = new Validator([0 => 'Ana', 4 => ['name' => 'Bob', 'extra' => true]], [
            0 => Str::required(),
            4 => Arr::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
        ]);

        $this->assertSame([0 => 'Ana', 4 => ['name' => 'Bob']], $validator->validate());
    }

    public function testSelectedScalarCannotBeReplacedByALiteralDescendant(): void
    {
        $rules = ['a.b' => Integer::required(), 'a' => Str::required()];
        $validator = new Validator(['a' => 'x', 'a.b' => 2]);

        foreach ([$rules, array_reverse($rules, true)] as $order) {
            $this->assertFalse($validator->setRules($order)->passes());
            $this->assertSame(['a' => ['The a must be an array.']], $validator->failing());
            $this->assertSame(['a' => 'x'], $validator->invalid());
        }

        $this->expectException(InvalidData::class);
        $validator->validated();
    }

    public function testPathConflictStopsAtTheFirstFailureAndResetsOnReuse(): void
    {
        $validator = new Validator(['a.b' => null, 'a.b.c' => 2], [
            'a.b' => Str::nullable(),
            'a.b.c' => Integer::required(),
            'missing' => Str::required(),
        ]);

        $this->assertTrue($validator->stopOnFailure()->fails());
        $this->assertSame(['a.b'], array_keys($validator->failing()));
        $this->assertSame(['a' => ['b' => null]], $validator->invalid());

        $validator->setData(['a' => 'x'])->setRules(['a.b' => Integer::optional(), 'a' => Str::required()]);
        $this->assertSame(['a' => 'x'], $validator->validate());
        $this->assertSame([], $validator->invalid());

        $validator->setData(['a' => 'x', 'a.b' => 2])->setRules(['a.b' => Integer::required()]);
        $this->assertSame(['a' => ['b' => 2]], $validator->validate());
    }

    public function testPathConflictOnlyAppliesToPresentDescendantsOfALiteralArray(): void
    {
        $rules = ['a.b.c' => Integer::optional(), 'a' => Str::required()];
        $validator = new Validator();

        foreach ([$rules, array_reverse($rules, true)] as $order) {
            $validator->setRules($order)->setData(['a' => 'x', 'a.b' => ['c' => 2]]);
            $this->assertTrue($validator->fails());
            $this->assertSame(['a' => 'x'], $validator->invalid());

            $validator->setData(['a' => 'x', 'a.b' => [], 'a.b.c' => 2]);
            $this->assertSame(['a' => 'x'], $validator->validate());
        }
    }

    public function testListWithoutDefinitionCannotFillUnselectedArrayIndices(): void
    {
        $rules = [
            'user.tags' => Arr::required()->define([1 => Str::required()]),
            'user' => Arr::required()->define(['tags' => ArrList::required()]),
        ];
        $validator = new Validator(['user' => ['tags' => ['a', 'b', 'c']]]);

        foreach ([$rules, array_reverse($rules, true)] as $order) {
            $this->assertSame(['user' => ['tags' => [1 => 'b']]], $validator->setRules($order)->validate());
        }
    }

    public function testExplicitIndexBeforeListPreservesInputOrderAndJsonShape(): void
    {
        $input = ['tags' => ['a', 'b', 'c']];
        $rules = [
            'tags.1' => Str::required(),
            'tags' => ArrList::required()->define(Str::required()),
        ];
        $validator = new Validator($input, $rules);
        $result = $validator->validate();

        $this->assertTrue(array_is_list($result['tags']));
        $this->assertSame($input, $result);
        $this->assertSame('{"tags":["a","b","c"]}', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame($input, $validator->setRules(array_reverse($rules, true))->validate());
    }

    public function testArrayDefinitionProjectsOnlyDeclaredListIndicesInInputOrder(): void
    {
        $validator = new Validator(['tags' => ['a', 'b', 'c', 'extra']], [
            'tags.1' => Str::required(),
            'tags' => Arr::required()->define([Str::required(), Str::required(), Str::required()]),
        ]);

        $result = $validator->validate();
        $this->assertSame(['tags' => ['a', 'b', 'c']], $result);
        $this->assertTrue(array_is_list($result['tags']));
        $this->assertSame('{"tags":["a","b","c"]}', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testSparseArrayDefinitionPreservesIndicesAndProjectedChildren(): void
    {
        $item = Arr::required()->define(['name' => Str::nullable()]);
        $validator = new Validator(['items' => [['tags' => [
            ['name' => null, 'extra' => 1],
            ['name' => 'Skipped'],
            ['name' => 'Ana', 'extra' => 2],
        ]]]], [
            'items' => Collection::required()->define([
                'tags' => Arr::required()->define([2 => $item, 0 => $item, 4 => Str::optional()]),
            ]),
        ]);

        $this->assertSame(['items' => [['tags' => [
            0 => ['name' => null],
            2 => ['name' => 'Ana'],
        ]]]], $validator->validate());
    }

    public function testExplicitDescendantsPreserveNestedListAndCollectionOrder(): void
    {
        $input = ['items' => [
            ['tags' => ['a', 'b'], 'extra' => 1],
            ['tags' => ['c', 'd'], 'extra' => 2],
        ]];
        $validator = new Validator($input, [
            'items.1.tags.1' => Str::required(),
            'items.1' => Arr::required(),
            'items' => Collection::required()->define([
                'tags' => ArrList::required()->define(Str::required()),
            ]),
        ]);

        $this->assertSame(['items' => [
            ['tags' => ['a', 'b']],
            ['tags' => ['c', 'd']],
        ]], $validator->validate());
    }

    public function testDefinedChildFiltersCopiedParentInEitherRuleOrder(): void
    {
        $input = ['user' => ['id' => 1, 'profile' => ['name' => 'Ana', 'extra' => true]]];
        $rules = [
            'user' => Arr::required(),
            'user.profile' => Arr::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
        ];
        $expected = ['user' => ['id' => 1, 'profile' => ['name' => 'Ana']]];
        $validator = new Validator($input, $rules);

        $this->assertSame($expected, $validator->validate());
        $this->assertSame($expected, $validator->setRules(array_reverse($rules, true))->validate());
        $rules['user.profile'] = Arr::required()->define([]);
        $this->assertSame(['user' => ['id' => 1, 'profile' => []]], $validator->setRules($rules)->validate());
        $this->assertSame($input, $validator->setRules(['user' => Arr::required()])->validate());
    }

    public function testDefinedGrandchildFiltersCopiedDataThroughAnImplicitParent(): void
    {
        $input = ['user' => ['details' => ['id' => 5, 'profile' => ['name' => null, 'extra' => true]]]];
        $validator = new Validator($input, [
            'user.details.profile.name' => Str::nullable(),
            'user.details.profile' => Arr::required()->define(['nickname' => Str::optional()]),
            'user' => Arr::required(),
        ]);

        $this->assertSame(['user' => ['details' => ['id' => 5, 'profile' => ['name' => null]]]], $validator->validate());
    }

    public function testCollectionWithoutDefinitionRejectsInvalidItemsByIndex(): void
    {
        $validator = new Validator(['items' => [['name' => 'Ana'], 42, null, false, 'invalid']], [
            'items' => Collection::required(),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['items.1', 'items.2', 'items.3', 'items.4'], array_keys($validator->failing()));
        $this->assertSame(['items' => [1 => 42, 2 => null, 3 => false, 4 => 'invalid']], $validator->invalid());
        $this->assertTrue($validator->stopOnFailure()->fails());
        $this->assertSame(['items.1'], array_keys($validator->failing()));

        $input = ['items' => [['name' => 'Ana', 'extra' => true], []]];
        $this->assertSame($input, $validator->setData($input)->validate());
    }

    public function testLiteralKeysCannotHideInvalidCollectionItems(): void
    {
        foreach ([Collection::required(), Collection::required()->define(['name' => Str::required()])] as $type) {
            $validator = new Validator([
                'items' => [['name' => 'Ana'], 42, null],
                'items.1' => ['extra' => true],
                'items.2' => ['name' => 'Bob'],
            ], ['items' => $type]);

            $this->assertTrue($validator->fails());
            $this->assertSame(['items.1', 'items.2'], array_keys($validator->failing()));
            $this->assertSame(['The items.1 must be an array.'], $validator->failing()['items.1']);
            $this->assertSame(['items' => [1 => 42, 2 => null]], $validator->invalid());
            $this->assertTrue($validator->stopOnFailure()->fails());
            $this->assertSame(['items' => [1 => 42]], $validator->invalid());
        }
    }

    public function testNestedCollectionRulesReadOnlyTheActualDescendants(): void
    {
        $input = [
            'user.items' => [['name' => 'Shadow']],
            'user.items.0.name' => 'Shadow',
            'user.items.0.nickname' => 'Shadow',
            'user' => ['items' => [[]]],
        ];
        $validator = new Validator($input, [
            'user' => Arr::required()->define([
                'items' => Collection::required()->define(['name' => Str::required(), 'nickname' => Str::optional()]),
            ]),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['user.items.0.name'], array_keys($validator->failing()));
        $this->assertSame(['user' => ['items' => [['name' => null]]]], $validator->invalid());

        $input['user']['items'][0]['name'] = 'Ana';
        $this->assertSame($input['user'], $validator->setData($input)->validate()['user']);
        $this->assertSame([], $validator->invalid());
    }

    public function testLiteralDottedFieldsRemainAvailableWithoutANestedParent(): void
    {
        $validator = new Validator([
            'user.name' => 'Ana',
            'user.nickname' => null,
            'user.items' => [['name' => 'Book', 'extra' => true]],
            'user.items.0.name' => 'Shadow',
        ], [
            'user.name' => Str::required(),
            'user.nickname' => Str::nullable(),
            'user.items' => Collection::required()->define(['name' => Str::required()]),
        ]);

        $this->assertSame(['user' => [
            'name' => 'Ana',
            'nickname' => null,
            'items' => [['name' => 'Book']],
        ]], $validator->validate());
    }

    public function testInvalidPreservesCollectionSizeFailuresIncludingRejectedChildren(): void
    {
        foreach ([Collection::required()->min(2), Collection::required()->max(0), Collection::required()->size(2)] as $type) {
            $input = ['user' => ['items' => [['name' => 'Ana', 'extra' => 1]]]];
            $validator = new Validator($input, [
                'user' => Arr::required()->define(['items' => $type->define(['name' => Str::required()])]),
            ]);

            $this->assertTrue($validator->fails());
            $this->assertSame(['user.items'], array_keys($validator->failing()));
            $this->assertSame($input, $validator->invalid());

            unset($input['user']['items'][0]['name']);
            $this->assertTrue($validator->setData($input)->fails());
            $this->assertSame(['user.items', 'user.items.0.name'], array_keys($validator->failing()));
            $this->assertSame($input, $validator->invalid());
        }
    }

    public function testStructurallyInvalidCollectionReportsRejectedItemsAndResetsOnReuse(): void
    {
        $validator = new Validator(['items' => [42, 43]], [
            'items' => Collection::required()->min(2)->define(['name' => Str::required()]),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['items', 'items.0', 'items.1'], array_keys($validator->failing()));
        $this->assertSame(['items' => [42, 43]], $validator->invalid());

        $input = ['items' => [['name' => 'Ana']]];
        $this->assertTrue($validator->setData($input)->fails());
        $this->assertSame($input, $validator->invalid());
    }

    public function testRejectedAncestorMatchesWholeSegmentsOnly(): void
    {
        $items = array_fill(0, 11, ['name' => 'Ana', 'extra' => true]);
        $items[1] = ['other' => 1];
        $items[10]['name'] = 42;
        $validator = new Validator(['items' => $items], [
            'items.1' => Arr::required()->min(2)->define(['name' => Str::required()]),
            'items.10.name' => Str::required(),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['items' => [1 => ['other' => 1], 10 => ['name' => 42]]], $validator->invalid());
    }

    public function testContainerSizeFailureOverridesStructuralAndChildFailures(): void
    {
        $input = ['user' => ['items' => ['name' => 42, 'bad' => []]]];
        $parent = Arr::required()->define([
            'items' => Dictionary::required()->define(['name' => Str::required()]),
        ]);
        $validator = new Validator($input);

        foreach ([Arr::required()->min(3), Arr::required()->max(1), Arr::required()->size(3)] as $type) {
            $rules = ['user' => $parent, 'user.items' => $type->define([])];

            foreach ([$rules, array_reverse($rules, true)] as $order) {
                $this->assertTrue($validator->setRules($order)->fails());
                $this->assertCount(2, $validator->failing()['user.items']);
                $this->assertArrayHasKey('user.items.name', $validator->failing());
                $this->assertSame($input, $validator->invalid());
            }
        }

        $this->assertTrue($validator->setRules(['user' => $parent])->fails());
        $this->assertSame(['user' => ['items' => ['name' => 42]]], $validator->invalid());
    }

    public function testNestedStructuralFailuresKeepOnlyTheRejectedChild(): void
    {
        $rules = ['user' => Dictionary::required(), 'user.items' => Dictionary::required()];
        $validator = new Validator(['user' => ['id' => 1, 'items' => ['bad' => []]]]);

        foreach ([$rules, array_reverse($rules, true)] as $order) {
            $this->assertTrue($validator->setRules($order)->fails());
            $this->assertCount(2, $validator->failing());
            $this->assertSame(['user' => ['items' => ['bad' => []]]], $validator->invalid());
        }
    }

    public function testRejectedScalarTakesPrecedenceOverItsMissingDescendants(): void
    {
        foreach ([Dictionary::required(), Collection::required(), Arr::required()] as $type) {
            $rules = [
                'user.items.name' => Str::required(),
                'user' => Arr::required()->define(['items' => $type]),
            ];
            $input = ['user' => ['items' => 42]];
            $validator = new Validator($input);

            foreach ([$rules, array_reverse($rules, true)] as $order) {
                $this->assertTrue($validator->setRules($order)->fails());
                $this->assertArrayHasKey('user.items', $validator->failing());
                $this->assertArrayHasKey('user.items.name', $validator->failing());
                $this->assertSame($input, $validator->invalid());
            }
        }
    }

    public function testInvalidPreservesAnArrayRejectedByItsOwnRules(): void
    {
        foreach ([
            Arr::required()->min(2),
            Arr::required()->max(0),
            Arr::required()->size(2),
            Dictionary::required()->min(2),
            Dictionary::required()->max(0),
            Dictionary::required()->size(2),
        ] as $type) {
            $input = ['items' => [['details' => ['name' => 'Ana']]]];
            $validator = new Validator($input, [
                'items' => Collection::required()->define([
                    'details' => $type->define(['name' => Str::required()]),
                ]),
            ]);

            $this->assertTrue($validator->fails());
            $this->assertSame(['items.0.details'], array_keys($validator->failing()));
            $this->assertSame($input, $validator->invalid());
        }
    }

    public function testInvalidKeepsTheWholeRejectedParentOrOnlyItsRejectedChildren(): void
    {
        $input = ['user' => ['name' => 42, 'extra' => true]];
        $definition = ['name' => Str::required(), 'missing' => Str::required()];
        $validator = new Validator($input, ['user' => Arr::required()->min(3)->define($definition)]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['user', 'user.name', 'user.missing'], array_keys($validator->failing()));
        $this->assertSame($input, $validator->invalid());

        $this->assertTrue($validator->setRules(['user' => Arr::required()->define($definition)])->fails());
        $this->assertSame(['user' => ['name' => 42, 'missing' => null]], $validator->invalid());
    }

    public function testDictionarySizeFailureTakesPrecedenceOverChildFailures(): void
    {
        $input = ['user' => ['profile' => ['name' => 42, 'extra' => true]]];
        $validator = new Validator($input, [
            'user.profile' => Dictionary::required()->min(3)->define([
                'name' => Str::required(),
                'missing' => Str::required(),
            ]),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['user.profile', 'user.profile.name', 'user.profile.missing'], array_keys($validator->failing()));
        $this->assertSame($input, $validator->invalid());
        $this->assertTrue($validator->stopOnFailure()->fails());
        $this->assertSame(['user.profile'], array_keys($validator->failing()));
        $this->assertSame($input, $validator->invalid());

        $input['user']['profile']['other'] = 'test';
        $this->assertTrue($validator->setData($input)->fails());
        $this->assertSame(['user' => ['profile' => ['name' => 42]]], $validator->invalid());
    }

    public function testInvalidPreservesDictionaryWhenOnlyItsStructureFails(): void
    {
        $input = ['profile' => ['name' => 'Ana', 'extra' => []]];
        $validator = new Validator($input, [
            'profile' => Dictionary::required()->define(['name' => Str::required()]),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame(['profile'], array_keys($validator->failing()));
        $this->assertSame($input, $validator->invalid());
    }

    public function testNestedRequirementsReportMessagesAndRetainMissingInvalidFields(): void
    {
        $validator = new Validator(['items' => [['nickname' => '']]], [
            'items' => Collection::required()->define([
                'name' => Str::nullable(),
                'nickname' => Str::optional(),
            ]),
        ]);

        $this->assertFalse($validator->passes());
        $this->assertSame([
            'items.0.name' => ['The items.0.name field is required.'],
            'items.0.nickname' => ['The items.0.nickname field is required.'],
        ], $validator->failing());
        $this->assertSame(['items' => [['name' => null, 'nickname' => '']]], $validator->invalid());

        $this->assertSame(['items' => [['name' => null]]], $validator->setData(['items' => [['name' => null]]])->validate());
        $this->assertSame([], $validator->failing());
    }

    /** @dataProvider decimalPlaces */
    public function testCountsDecimalPlacesInExactAndRangeRules(float $value, int $places): void
    {
        $validator = new Validator(['amount' => $value]);
        $originalPrecision = ini_get('precision');
        $originalSerializePrecision = ini_get('serialize_precision');

        try {
            ini_set('precision', '2');

            foreach (['-1', '2', '17'] as $precision) {
                ini_set('serialize_precision', $precision);
                $validator->setRules([
                    'amount' => Floating::required()->decimals($places)->decimalsBetween($places, $places),
                ]);
                $this->assertTrue($validator->passes(), "serialize_precision={$precision}");
                $this->assertSame(['amount' => $value], $validator->validated());
                $this->assertTrue($validator->setRules(['amount' => Floating::required()->decimals($places + 1)])->fails());
                $this->assertTrue($validator->setRules(['amount' => Floating::required()->decimalsBetween($places + 1, $places + 2)])->fails());
            }
        } finally {
            ini_set('precision', $originalPrecision);
            ini_set('serialize_precision', $originalSerializePrecision);
        }
    }

    public static function decimalPlaces(): array
    {
        return [
            'zero' => [0.0, 0],
            'whole number' => [1.0, 0],
            'one decimal place' => [0.1, 1],
            'three decimal places' => [1.234, 3],
            'negative fraction' => [-1.25, 2],
            'high precision' => [1.234567890123456, 15],
            'small power of ten' => [1.0e-7, 7],
            'fraction with exponent' => [1.25e-7, 9],
            'large whole number' => [1.0e20, 0],
            'negative scientific notation' => [-1.25e-7, 9],
            'positive exponent' => [1.2345678901234568e16, 0],
        ];
    }

    public function testDecimalErrorsDescribeTheRequiredPrecision(): void
    {
        $validator = new Validator(['amount' => 1.0, 'rate' => 1.0, 'tax' => 1.0], [
            'amount' => Floating::required()->decimals(2),
            'rate' => Floating::required()->decimalsBetween(1, 3),
            'tax' => Floating::required()->decimalsBetween(1),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame([
            'amount' => ['The amount must have exactly 2 decimal places.'],
            'rate' => ['The rate must have between 1 and 3 decimal places.'],
            'tax' => ['The tax must have exactly 1 decimal place.'],
        ], $validator->failing());
    }

    public function testDecimalRulesRejectNonFiniteValues(): void
    {
        foreach ([INF, -INF, NAN] as $value) {
            $validator = new Validator(['exact' => $value, 'range' => $value], [
                'exact' => Floating::required()->decimals(0),
                'range' => Floating::required()->decimalsBetween(0, 2),
            ]);

            $this->assertTrue($validator->fails());
            $this->assertSame(['exact', 'range'], array_keys($validator->failing()));
        }
    }

    public function testSingleDecimalRangeArgumentRequiresThatExactCount(): void
    {
        $validator = new Validator(['amount' => 1.25], ['amount' => Floating::required()->decimalsBetween(2)]);

        $this->assertTrue($validator->passes());
        $this->assertFalse($validator->setData(['amount' => 1.2])->passes());
    }

    public function testDateFormatRejectsParsingWarningsAndNullBytes(): void
    {
        $rule = new Format('Y-m-d');
        $rule->setField('date');

        foreach (['2026-02-30', '2025-02-29', '2026-13-01', "2026-01-01\0", '2026/01/01', null, []] as $value) {
            $this->assertFalse($rule->setData(['date' => $value])->passes());
        }

        $this->assertTrue($rule->setData(['date' => '2024-02-29'])->passes());
    }

    public function testInvalidDatesReturnFieldErrorsAndAllowReuse(): void
    {
        $validator = new Validator([], ['date' => Date::required()->format('Y-m-d')]);

        foreach (['2026-02-30', "2026-01-01\0", '2026/01/01'] as $value) {
            $this->assertTrue($validator->setData(['date' => $value])->fails());
            $this->assertSame(['date'], array_keys($validator->failing()));
        }

        $this->assertTrue($validator->setData(['date' => '2024-02-29'])->passes());
    }

    public function testSignedNumericLimitsAreInclusive(): void
    {
        $validator = new Validator([], [
            'int' => Integer::required()->min(-5)->max(-1),
            'float' => Floating::required()->between(-1.5, 0.5),
        ]);

        $this->assertTrue($validator->setData(['int' => -5, 'float' => -1.5])->passes());
        $this->assertTrue($validator->setData(['int' => -1, 'float' => 0.5])->passes());
        $this->assertFalse($validator->setData(['int' => 0, 'float' => -1.6])->passes());
        $this->assertSame(['int', 'float'], array_keys($validator->failing()));
    }

    public function testCountRangesNormalizeNegativeLimitsBeforeComparingThem(): void
    {
        $validator = new Validator([], [
            'integer' => Integer::required()->digitsBetween(-2, -4),
            'float' => Floating::required()->digitsBetween(-2, -4),
            'decimals' => Floating::required()->decimalsBetween(-2, -4),
            'signed' => Integer::required()->between(-10, -5),
        ]);

        $this->assertTrue($validator->setData(['integer' => 12, 'float' => 12.5, 'decimals' => 0.12, 'signed' => -10])->passes());
        $this->assertTrue($validator->setData(['integer' => 1234, 'float' => 1234.5, 'decimals' => 0.1234, 'signed' => -5])->passes());
        $this->assertTrue($validator->setData(['integer' => 12345, 'float' => 1.5, 'decimals' => 0.1, 'signed' => 5])->fails());
        $this->assertSame(['integer', 'float', 'decimals', 'signed'], array_keys($validator->failing()));
    }

    /** @dataProvider invertedCountRanges */
    public function testRejectsInvertedNormalizedCountRanges(string $type, string $method): void
    {
        $this->expectException(InvalidArgumentException::class);

        $type::required()->{$method}(-4, -2);
    }

    public static function invertedCountRanges(): array
    {
        return [
            'integer digits' => [Integer::class, 'digitsBetween'],
            'floating digits' => [Floating::class, 'digitsBetween'],
            'decimal places' => [Floating::class, 'decimalsBetween'],
        ];
    }

    public function testFormRequestReturnsProjectedDataAndReadableValidationErrors(): void
    {
        $handler = new ClosureRequestHandler(
            fn (NestedUserRequest $request): Response => response()->json($request->validated()),
            NestedUserRequest::class,
        );

        $valid = $handler->handleRequest($this->jsonRequest('{"user":{"name":null,"extra":true}}'));

        $this->assertSame(200, $valid->getStatus());
        $this->assertSame(['user' => ['name' => null]], json_decode(buffer($valid->getBody()), true));

        $invalid = $handler->handleRequest($this->jsonRequest('{"user":{"nickname":""}}'));

        $this->assertSame(422, $invalid->getStatus());
        $this->assertSame([
            'user.name' => ['The user.name field is required.'],
            'user.nickname' => ['The user.nickname field is required.'],
        ], json_decode(buffer($invalid->getBody()), true));
    }

    public function testInvertedRangeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Integer::required()->between(5, -5);
    }

    public function testInvertedFloatingRangeIsRejectedWhenConstructed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Floating::required()->between(-2.5, -4.5);
    }

    public static function invalidDictionaryDefinitions(): array
    {
        return [
            'list' => [['value']],
            'dictionary without rules' => [['key' => 'value']],
            'dictionary without scalar type' => [['key' => ArrList::required()]],
        ];
    }

    public static function invalidCollectionDefinitions(): array
    {
        return [
            'list' => [['value']],
            'dictionary without rules' => [['key' => 'value']],
        ];
    }

    public static function validOptionalData(): array
    {
        return [
            'present value' => [['full_name' => 'John Doe', 'address' => '350 Fifth Avenue']],
            'missing value' => [['full_name' => 'John Doe']],
        ];
    }

    public static function invalidOptionalData(): array
    {
        return [
            'null value' => [['full_name' => 'John Doe', 'address' => null]],
            'empty value' => [['full_name' => 'John Doe', 'address' => '']],
            'empty value with space' => [['full_name' => 'John Doe', 'address' => ' ']],
        ];
    }

    public static function validNullableData(): array
    {
        return [
            'present value' => [['full_name' => 'John Doe', 'address' => '350 Fifth Avenue']],
            'null value' => [['full_name' => 'John Doe', 'address' => null]],
        ];
    }

    public static function invalidNullableData(): array
    {
        return [
            'missing value' => [['full_name' => 'John Doe']],
            'empty value' => [['full_name' => 'John Doe', 'address' => '']],
            'empty value with space' => [['full_name' => 'John Doe', 'address' => ' ']],
        ];
    }

    public static function relatedDates(): array
    {
        return [
            'date is equal to related date' => [
                [
                    'departure_date' => Dates::now()->toDateString(),
                    'return_date' => Dates::now()->toDateString(),
                ],
                true,
            ],
            'date is not equal to related date' => [
                [
                    'departure_date' => Dates::now()->toDateString(),
                    'return_date' => Dates::now()->addDay()->toDateString(),
                ],
                false,
            ],
        ];
    }

    public static function relatedDatesInDictionary(): array
    {
        return [
            'date is equal to related date' => [
                [
                    'dates' => [
                        'departure_date' => Dates::now()->toDateString(),
                        'return_date' => Dates::now()->toDateString(),
                    ],
                ],
                true,
            ],
            'date is not equal to related date' => [
                [
                    'dates' => [
                        'departure_date' => Dates::now()->toDateString(),
                        'return_date' => Dates::now()->addDay()->toDateString(),
                    ],
                ],
                false,
            ],
        ];
    }

    public static function relatedDatesInCollection(): array
    {
        return [
            'date is equal to related date' => [
                [
                    'flies' => [
                        [
                            'departure_date' => Dates::now()->toDateString(),
                            'return_date' => Dates::now()->toDateString(),
                        ],
                    ],
                ],
                true,
            ],
            'date is not equal to related date' => [
                [
                    'flies' => [
                        [
                            'departure_date' => Dates::now()->toDateString(),
                            'return_date' => Dates::now()->addDay()->toDateString(),
                        ],
                    ],
                ],
                false,
            ],
        ];
    }

    private function jsonRequest(string $body): ServerRequest
    {
        return new ServerRequest(
            $this->createMock(Client::class),
            'POST',
            Http::new('http://localhost/'),
            ['Content-Type' => 'application/json'],
            $body,
        );
    }
}
