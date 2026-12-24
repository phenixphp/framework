<?php

declare(strict_types=1);

namespace Tests\Unit\Validation\Rules;

use Amp\Http\Server\FormParser\BufferedFile;
use InvalidArgumentException;
use Phenix\App;
use Phenix\Translation\Translator;
use Phenix\Validation\Rules\Between;
use PHPUnit\Framework\TestCase;

class BetweenTest extends TestCase
{
    protected function setUp(): void
    {
        $app = new App(__DIR__);
        $catalog = implode(DIRECTORY_SEPARATOR, [dirname(__DIR__, 3), 'fixtures', 'application', 'lang', 'en', 'validation.php']);
        $app->register(Translator::class, new Translator('en', 'en', [
            'en' => ['validation' => require $catalog],
        ]));
    }

    public function testArraySizeOutsideRangeFails(): void
    {
        $rule = new Between(2, 4);
        $rule->setField('items')->setData(['items' => ['a', 'b', 'c', 'd', 'e']]);

        $this->assertFalse($rule->passes());
        $this->assertStringContainsString('between 2 and 4 items', (string) $rule->message());
    }

    public function testArraySizeInsideRangePasses(): void
    {
        $rule = new Between(2, 4);
        $rule->setField('items')->setData(['items' => ['a', 'b', 'c']]);

        $this->assertTrue($rule->passes());
    }

    public function testSizesUseAbsoluteLimitsBeforeCheckingOrder(): void
    {
        $rule = new Between(-2, -4);
        $rule->setField('value');
        $file = new BufferedFile('test.txt', str_repeat('a', 3072), 'text/plain', []);

        foreach ([['a', 'b', 'c'], 'ab', 'abcd', $file] as $value) {
            $this->assertTrue($rule->setData(['value' => $value])->passes());
        }

        $this->assertFalse($rule->setData(['value' => 'abcde'])->passes());
        $this->assertStringContainsString('between 2 and 4 characters', (string) $rule->message());
    }

    public function testReusingRuleResolvesLimitsForEachValue(): void
    {
        $rule = new Between(-4, -2);
        $rule->setField('value');
        $this->assertTrue($rule->setData(['value' => -3])->passes());
        $this->assertFalse($rule->setData(['value' => 3])->passes());
        $this->assertStringContainsString('between -4 and -2', (string) $rule->message());

        $this->expectException(InvalidArgumentException::class);
        $rule->setData(['value' => [1, 2, 3]])->passes();
    }

    public function testDirectNumericRuleChecksSignedOrderWhenEvaluated(): void
    {
        $rule = new Between(-2, -4);
        $rule->setField('value')->setData(['value' => -3.5]);

        $this->expectException(InvalidArgumentException::class);
        $rule->passes();
    }
}
