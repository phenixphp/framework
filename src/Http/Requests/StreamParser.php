<?php

declare(strict_types=1);

namespace Phenix\Http\Requests;

use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\HttpStatus;
use Amp\Http\Server\FormParser\BufferedFile;
use Amp\Http\Server\FormParser\StreamedField;
use Amp\Http\Server\FormParser\StreamingFormParser;
use Amp\Http\Server\HttpErrorException;
use Amp\Http\Server\Request;
use Amp\Pipeline\ConcurrentIterator;
use Generator;
use Phenix\Http\Constants\ContentType;

use function strlen;

class StreamParser extends BodyParser
{
    protected StreamingFormParser $parser;
    protected array $files;
    protected array $data;

    public function __construct(
        protected int|null $bodySizeLimit = null,
        protected int|null $fieldCountLimit = null
    ) {
        $this->parser = new StreamingFormParser($fieldCountLimit);
        $this->files = [];
        $this->data = [];
    }

    public static function fromRequest(Request $request, array $options = []): self
    {
        $bodySizeLimit = $options['body_size_limit'] ?? 120 * 1024 * 1024;
        $fieldCountLimit = $options['field_count_limit'] ?? null;

        $parser = new self($bodySizeLimit, $fieldCountLimit);

        return $parser->parse($request);
    }

    public function has(string $key): bool
    {
        return $this->hasFile($key) || isset($this->data[$key]);
    }

    public function get(string $key, array|string|int|null $default = null): BufferedFile|array|string|int|null
    {
        if ($this->hasFile($key)) {
            return $this->getFile($key);
        }

        return $this->data[$key] ?? $default;
    }

    public function integer(string $key): int|null
    {
        $value = $this->data[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public function hasFile(string $key): bool
    {
        return isset($this->files[$key]);
    }

    public function getFile(string $key): BufferedFile|null
    {
        return $this->files[$key] ?? null;
    }

    public function files(): array
    {
        return $this->files;
    }

    public function toArray(): array
    {
        return array_replace($this->data, $this->files);
    }

    protected function parse(Request $request): self
    {
        $body = $request->getBody();

        if ($this->bodySizeLimit !== null) {
            $body->increaseSizeLimit($this->bodySizeLimit);
        }

        if (ContentType::fromValue($request->getHeader('content-type')) === ContentType::FORM_URLENCODED) {
            try {
                $this->data = FormParser::fromRequest($request, [
                    'body_size_limit' => $this->bodySizeLimit ?? PHP_INT_MAX,
                    'field_count_limit' => $this->fieldCountLimit,
                ])->toArray();
            } finally {
                $body->close();
            }

            return $this;
        }

        $parsingRequest = clone $request;
        $limitedBody = new ReadableIterableStream($this->countBytes($request));
        $parsingRequest->setBody($limitedBody);

        /** @var ConcurrentIterator<StreamedField> $iterator */
        $iterator = $this->parser->parseForm($parsingRequest);

        try {
            while ($iterator->continue()) {
                $field = $iterator->getValue();
                $value = $field->buffer();

                if ($field->isFile()) {
                    $this->files[$field->getName()] = new BufferedFile(
                        $field->getFilename(),
                        $value,
                        $field->getMimeType(),
                        $field->getHeaderPairs()
                    );
                } else {
                    $this->data[$field->getName()] = $value;
                }
            }

            // Multipart parsing can stop at the closing boundary before reaching EOF.
            while ($limitedBody->read() !== null) {
                // Discard the multipart epilogue so its bytes count toward the body size limit.
            }
        } finally {
            $iterator->dispose();
            $limitedBody->close();
            $body->close();
        }

        return $this;
    }

    private function countBytes(Request $request): Generator
    {
        $body = $request->getBody();
        $bytes = 0;

        while (($chunk = $body->read()) !== null) {
            $bytes += strlen($chunk);

            if ($this->bodySizeLimit !== null && $bytes > $this->bodySizeLimit) {
                throw new HttpErrorException(HttpStatus::PAYLOAD_TOO_LARGE, 'Request body is too large');
            }

            yield $chunk;
        }
    }
}
