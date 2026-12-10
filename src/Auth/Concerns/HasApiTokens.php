<?php

declare(strict_types=1);

namespace Phenix\Auth\Concerns;

use Fiber;
use Phenix\Auth\AuthenticationToken;
use Phenix\Auth\Events\TokenCreated;
use Phenix\Auth\Events\TokenRefreshCompleted;
use Phenix\Auth\Exceptions\TokenRefreshConflict;
use Phenix\Auth\PersonalAccessToken;
use Phenix\Auth\PersonalAccessTokenQuery;
use Phenix\Database\TransactionContext;
use Phenix\Database\TransactionManager;
use Phenix\Exceptions\RuntimeException;
use Phenix\Facades\Event;
use Phenix\Util\Date;
use Phenix\Util\Str;

use function Amp\async;
use function sprintf;

trait HasApiTokens
{
    protected PersonalAccessToken|null $accessToken = null;

    public function token(): PersonalAccessToken
    {
        $model = new (config('auth.tokens.model'));
        $model->id = Str::uuid()->toString();
        $model->tokenableType = static::class;
        $model->tokenableId = $this->getKey();

        return $model;
    }

    public function tokens(): PersonalAccessTokenQuery
    {
        $model = new (config('auth.tokens.model'));

        return $model::query()
            ->whereEqual('tokenable_type', static::class)
            ->whereEqual('tokenable_id', $this->getKey());
    }

    public function createToken(string $name, array $abilities = ['*'], Date|null $expiresAt = null): AuthenticationToken
    {
        [$token, $credential] = $this->persistToken($name, $abilities, $expiresAt);

        Event::emitAsync(new TokenCreated($token));

        return $credential;
    }

    /** @return array{PersonalAccessToken, AuthenticationToken} */
    private function persistToken(
        string $name,
        array $abilities,
        Date|null $expiresAt,
        TransactionManager|null $transaction = null,
    ): array {
        $plainTextToken = $this->generateTokenValue();
        $expiresAt ??= Date::now()->addMinutes(config('auth.tokens.expiration', 60 * 12));

        $token = $this->token();
        $token->name = $name;
        $token->token = hash('sha256', $plainTextToken);
        $token->abilities = json_encode($abilities);
        $token->expiresAt = $expiresAt;
        if (! $token->save($transaction)) {
            throw new RuntimeException('Unable to persist the access token.');
        }

        return [
            $token,
            new AuthenticationToken(id: $token->id, token: $plainTextToken, expiresAt: $expiresAt),
        ];
    }

    public function generateTokenValue(): string
    {
        $entropy = bin2hex(random_bytes(32));
        $checksum = substr(hash('sha256', $entropy), 0, 8);

        return sprintf(
            '%s%s_%s',
            config('auth.tokens.prefix', ''),
            $entropy,
            $checksum
        );
    }

    public function currentAccessToken(): PersonalAccessToken|null
    {
        return $this->accessToken;
    }

    public function withAccessToken(PersonalAccessToken $accessToken): static
    {
        $this->accessToken = $accessToken;

        return $this;
    }

    public function refreshToken(string $name, array|null $abilities = null, Date|null $expiresAt = null): AuthenticationToken
    {
        $previous = $this->currentAccessToken();

        if ($previous === null) {
            return $this->createToken($name, $abilities ?? ['*'], $expiresAt);
        }

        if (Fiber::getCurrent() === null) {
            return async($this->refreshToken(...), $name, $abilities, $expiresAt)->await();
        }

        $abilities ??= $previous->getAbilities() ?? [];
        $rotation = $previous::query();

        if (($connection = $previous->getConnection()) !== null) {
            $rotation->connection($connection);
        }

        $now = Date::now();
        $previousExpiration = $previous->expiresAt->toDateTimeString();
        $replacement = $rotation->transaction(function (TransactionManager $transaction) use ($previous, $previousExpiration, $now, $name, $abilities, $expiresAt) {
            // Each supported driver reports the affected rows of a plain UPDATE.
            // The expiration predicate and write acquire the claim in one statement.
            $claimed = $previous::query($transaction)
                ->whereEqual($previous->getModelKeyName(), $previous->getKey())
                ->whereEqual('expires_at', $previousExpiration)
                ->whereGreaterThan('expires_at', $now->toDateTimeString())
                ->updateAffectedRows(['expires_at' => $now->toDateTimeString()]);

            if ($claimed === 0) {
                return null;
            }

            if ($claimed !== 1) {
                throw new RuntimeException('Unable to confirm the access token rotation.');
            }

            return $this->persistToken($name, $abilities, $expiresAt, $transaction);
        });

        if ($replacement === null) {
            throw new TokenRefreshConflict('The access token has expired, been revoked, or already been refreshed.');
        }

        [$token, $newToken] = $replacement;
        $publish = static function () use ($previous, $now, $token, $newToken): void {
            $previous->expiresAt = $now;
            Event::emitAsync(new TokenCreated($token));
            Event::emitAsync(new TokenRefreshCompleted($previous, $newToken));
        };

        if (($parent = TransactionContext::getCurrentNode()) === null) {
            $publish();
        } else {
            // Defer publication until the database commits, including drivers that invoke
            // a nested transaction's commit callback when its savepoint is released.
            $rolledBack = false;
            while ($parent->parent !== null) {
                $parent->transaction->onRollback(static function () use (&$rolledBack): void {
                    $rolledBack = true;
                });

                $parent = $parent->parent;
            }

            $parent->transaction->onCommit(static function () use (&$rolledBack, $publish): void {
                if (! $rolledBack) {
                    $publish();
                }
            });
        }

        return $newToken;
    }
}
