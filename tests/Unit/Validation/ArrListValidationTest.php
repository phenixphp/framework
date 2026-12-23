<?php

declare(strict_types=1);

namespace Tests\Unit\Validation;

use Phenix\Validation\Exceptions\InvalidData;
use Phenix\Validation\Types\Arr;
use Phenix\Validation\Types\ArrList;
use Phenix\Validation\Types\Str;
use Phenix\Validation\Validator;
use Tests\TestCase;

class ArrListValidationTest extends TestCase
{
    public function testEachScalarRuleReportsTheOriginalIndex(): void
    {
        $validator = new Validator(['days' => ['Mon', 42, 'M', 'Long', 'A12', 'Tue']], [
            'days' => ArrList::required()->define(Str::required()->min(3)->max(3)->matchAlpha()),
        ]);

        self::assertTrue($validator->fails());
        self::assertSame(['days.1', 'days.2', 'days.3', 'days.4'], array_keys($validator->failing()));
        self::assertSame(['days' => [1 => 42, 2 => 'M', 3 => 'Long', 4 => 'A12']], $validator->invalid());

        $this->expectException(InvalidData::class);
        $validator->validated();
    }

    public function testNestedListsStopAtFirstFailureAndResetOnReuse(): void
    {
        $validator = new Validator(['customer' => ['links' => ['abc', 42, 43]]], [
            'customer' => Arr::required()->define([
                'links' => ArrList::required()->define(Str::required()),
            ]),
        ]);

        self::assertFalse($validator->stopOnFailure()->passes());
        self::assertSame(['customer.links.1'], array_keys($validator->failing()));

        $data = ['customer' => ['links' => ['xyz', 'abc', 'xyz']]];
        self::assertSame($data, $validator->setData($data)->validate());
        self::assertSame([], $validator->failing());
    }

    public function testSkippedListsDoNotRunItemRules(): void
    {
        $validator = new Validator(['nullable' => null], [
            'missing' => ArrList::optional()->define(Str::required()),
            'nullable' => ArrList::nullable()->define(Str::required()),
        ]);

        self::assertTrue($validator->passes());
        self::assertSame([], $validator->failing());
    }

    public function testInvalidListStructureOnlyReportsTheParent(): void
    {
        $validator = new Validator([], [
            'days' => ArrList::required()->min(2)->define(Str::required()),
        ]);

        foreach (['abc', ['key' => 42], [[42], 42], [42], []] as $value) {
            self::assertFalse($validator->setData(['days' => $value])->passes());
            self::assertSame(['days'], array_keys($validator->failing()));
        }
    }
}
