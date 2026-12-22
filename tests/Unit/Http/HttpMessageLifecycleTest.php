<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use League\Uri\Http;
use Phenix\Facades\Config;
use Phenix\Http\Middlewares\ResponseHeaders;
use Phenix\Http\Request;
use Phenix\Http\Requests\FormParser;
use Phenix\Http\Requests\StreamParser;
use Phenix\Http\Response as HttpResponse;
use Phenix\Validation\Exceptions\InvalidData;
use Phenix\Validation\Validator;
use Tests\Feature\Requests\StoreUserRequest;
use Tests\TestCase;
use Tests\Unit\Http\Internal\CustomValidatorRequest;
use Tests\Unit\Http\Internal\StopOnFailureRequest;

use function Amp\delay;
use function strlen;

class HttpMessageLifecycleTest extends TestCase
{
    public function testInputReadsJsonScalarsAndUsesBodyBeforeQuery(): void
    {
        $request = new Request($this->request('application/json', '{"0":false,"rate":1.25,"name":null}'));

        $this->assertFalse($request->body('0'));
        $this->assertSame(1.25, $request->input('rate'));
        $this->assertNull($request->input('name', 'fallback'));
        $this->assertSame('test', $request->input('source'));
        $this->assertSame([0 => false, 'rate' => 1.25, 'name' => null, 'source' => 'test'], $request->all());

        $request->setBody('{"rate":3}');
        $this->assertSame(3, $request->body('rate'));
        $this->assertSame(['rate' => 3], $request->toArray());
    }

    public function testInputHelpersFollowChangesToTheCurrentUri(): void
    {
        $incoming = $this->request('application/json', '{"name":null,"enabled":false,"count":0}');
        $request = new Request($incoming);

        $request->setQueryParameter('source', 'updated');
        $request->addQueryParameter('page', '2');
        $this->assertSame('updated', $request->query('source'));
        $this->assertSame('2', $request->input('page'));
        $this->assertSame('updated', $request->all()['source']);

        $incoming->setQueryParameter('source', 'amp');
        $this->assertSame('amp', $request->input('source'));
        $request->setQueryParameters(['name' => 'query', 'enabled' => '1', 'count' => '2']);
        $this->assertSame(['name' => null, 'enabled' => false, 'count' => 0], $request->toArray());
        $this->assertNull($request->input('name'));
        $this->assertFalse($request->all()['enabled']);
        $this->assertSame(0, $request->input('count'));

        $request->replaceQueryParameters(['source' => 'replaced']);
        $this->assertSame('replaced', $request->query()->parameter('source'));
        $request->removeQueryParameter('source');
        $this->assertSame('fallback', $request->input('source', 'fallback'));

        $request->setQueryParameter('page', '3');
        $request->removeQuery();
        $this->assertSame($request->toArray(), $request->all());
    }

    public function testSubclassCanConfigureTheInheritedValidatorAndReadCurrentResults(): void
    {
        $request = new StopOnFailureRequest($this->request('application/json', '{"name":"too-long-name","email":"invalid"}'));

        $this->assertFalse($request->isValid());
        $this->assertSame(['name'], array_keys($request->errors()));
        $this->assertSame(['name' => 'too-long-name'], $request->invalidInput());

        $request->setBody('{"name":"Taylor","email":"taylor@example.org"}');
        $this->assertSame([], $request->invalidInput());
        $this->assertSame('Taylor', $request->validated()['name']);

        $request->setBody('{}');
        $this->assertCount(1, $request->errors());
    }

    public function testSharedValidatorKeepsResultsSeparateAcrossRequests(): void
    {
        $validator = (new Validator())->stopOnFailure();
        $first = new CustomValidatorRequest(
            $this->request('application/json', '{"name":"Taylor","email":"taylor@example.org"}'),
            $validator
        );
        $second = new CustomValidatorRequest(
            $this->request('application/json', '{"name":"Alex","email":"alex@example.org"}'),
            $validator
        );

        $this->assertSame('Taylor', $first->validated()['name']);
        $this->assertSame('Alex', $second->validated()['name']);
        $this->assertSame('Taylor', $first->validated()['name']);
        $second->setBody('{}');
        $this->assertCount(1, $second->errors());
        $this->assertTrue($first->isValid());
        $this->assertSame([], $first->errors());
        $this->assertSame('Taylor', $first->validated()['name']);
        $this->assertSame([], $validator->failing());
    }

    public function testClonedFormRequestCanReplaceItsBodyIndependently(): void
    {
        $original = new StoreUserRequest(
            $this->request('application/json', '{"name":"Taylor","email":"taylor@example.org"}')
        );
        $this->assertTrue($original->isValid());
        $body = $original->getBody();
        $copy = clone $original;
        $this->assertSame('Taylor', $copy->validated()['name']);
        $copy->setBody('{"name":"Alex","email":"alex@example.org"}');

        $this->assertSame('Alex', $copy->validated()['name']);
        $this->assertSame('Taylor', $original->validated()['name']);
        $this->assertSame($body, $original->getBody());
        $original->setBody('{}');
        $this->assertFalse($original->isValid());
        $this->assertSame([], $copy->errors());
        $this->assertSame('Alex', $copy->validated()['name']);
    }

    public function testCustomValidatorIsAppliedToEachBody(): void
    {
        $valid = '{"name":"Taylor","email":"taylor@example.org"}';
        $validator = (new Validator())->stopOnFailure();
        $request = new CustomValidatorRequest($this->request('application/json', $valid), $validator);

        $this->assertTrue($request->isValid());
        $this->assertSame('Taylor', $request->validated()['name']);
        $request->setBody('{}');
        $this->assertCount(1, $request->errors());
        $this->assertFalse($request->isValid());
        $request->setBody($valid);
        $this->assertSame('Taylor', $request->validated()['name']);
        $this->assertSame([], $request->errors());
        $this->assertSame(3, $request->rulesCalls);
    }

    public function testFormRequestValidatesReplacementInBothDirections(): void
    {
        $valid = '{"name":"Taylor","email":"taylor@example.org"}';
        $request = new StoreUserRequest($this->request('application/json', $valid));

        $this->assertSame('Taylor', $request->validated()['name']);
        $request->setBody('{}');
        $this->assertNotEmpty($request->errors());
        $this->assertFalse($request->isValid());

        try {
            $request->validated();
            $this->fail('Expected the replacement body to fail validation.');
        } catch (InvalidData) {
            $request->setBody($valid);
        }

        $this->assertTrue($request->isValid());
        $this->assertSame([], $request->errors());
    }

    public function testIntegerReadsZeroInBothFormModes(): void
    {
        $type = 'application/x-www-form-urlencoded';
        $body = 'n=0&negative=-2&invalid=abc';

        foreach ([FormParser::class, StreamParser::class] as $parserClass) {
            $parser = $parserClass::fromRequest($this->request($type, $body));
            $this->assertSame(0, $parser->integer('n'));
            $this->assertSame(-2, $parser->integer('negative'));
            $this->assertNull($parser->integer('invalid'));
            $this->assertNull($parser->integer('missing'));
        }
    }

    public function testStreamedLimitCountsAllChunksAndSeparators(): void
    {
        $type = 'application/x-www-form-urlencoded';
        $request = $this->request($type, new ReadableIterableStream(['a=1234', '&b=5678']));
        $parser = StreamParser::fromRequest($request, ['body_size_limit' => 13]);

        $this->assertSame(['a' => '1234', 'b' => '5678'], $parser->toArray());

        $request = $this->request($type, new ReadableIterableStream(['a=1234', '&b=5678']));
        $this->expectException(HttpErrorException::class);
        $this->expectExceptionMessage('Request body is too large');

        try {
            StreamParser::fromRequest($request, ['body_size_limit' => 12]);
        } catch (HttpErrorException $exception) {
            $this->assertSame(413, $exception->getStatus());
            $this->assertTrue($request->getBody()->isClosed());

            throw $exception;
        }
    }

    public function testMultipartLimitIncludesTheEpilogueAndKeepsFileAccessSeparate(): void
    {
        $type = 'multipart/form-data; boundary=phenix';
        $part = "--phenix\r\nContent-Disposition: form-data; name=\"file\"; filename=\"note.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\nhello\r\n--phenix--\r\n";
        $request = $this->request($type, new ReadableIterableStream([$part, 'end']));
        $parser = StreamParser::fromRequest($request, ['body_size_limit' => strlen($part) + 3]);
        $this->assertSame('note.txt', $parser->getFile('file')?->getName());

        $request = $this->request($type, new ReadableIterableStream([$part, 'end']));
        $this->expectException(HttpErrorException::class);
        StreamParser::fromRequest($request, ['body_size_limit' => strlen($part) + 2]);
    }

    public function testUrlEncodedFieldLimitIsIndependentOfByteLimit(): void
    {
        $request = $this->request('application/x-www-form-urlencoded', 'a=1&b=2');
        $this->expectException(HttpErrorException::class);
        $this->expectExceptionMessage('Maximum number of variables exceeded');

        StreamParser::fromRequest($request, ['field_count_limit' => 1, 'body_size_limit' => 100]);
    }

    public function testNoResponseHeaderBuildersLeavesTheResponseAvailable(): void
    {
        Config::set('app.response.headers', []);
        $response = new Response();
        $handler = $this->createMock(RequestHandler::class);
        $handler->expects($this->once())->method('handleRequest')->willReturn($response);

        $this->assertSame(
            $response,
            (new ResponseHeaders())->handleRequest($this->request('application/json', ''), $handler)
        );
    }

    public function testClosingAnEventStreamFinishesTheProducer(): void
    {
        $closed = false;
        $response = (new HttpResponse())->eventStream(static function () use (&$closed): iterable {
            try {
                yield 'data: one';
                yield 'data: two';
            } finally {
                $closed = true;
            }
        })->send();
        $stream = $response->getBody();

        $this->assertSame("data: one\n\n", $stream->read());
        $stream->close();
        delay(0);

        $this->assertTrue($closed);
    }

    private function request(string $contentType, string|ReadableIterableStream $body): ServerRequest
    {
        return new ServerRequest(
            $this->createMock(Client::class),
            'POST',
            Http::new('http://localhost/?source=test&name=query'),
            ['Content-Type' => $contentType],
            $body
        );
    }
}
