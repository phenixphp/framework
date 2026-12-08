<?php

declare(strict_types=1);

namespace Phenix\Auth;

use LogicException;
use Phenix\Cache\Contracts\AtomicCounter;
use Phenix\Facades\Cache;
use Phenix\Facades\Config;
use Phenix\Util\Date;

use function sprintf;

class AuthenticationManager
{
    private User|null $user = null;

    public function user(): User|null
    {
        return $this->user;
    }

    public function setUser(User $user): void
    {
        $this->user = $user;
    }

    public function validate(string $token): bool
    {
        $hashedToken = hash('sha256', $token);

        /** @var class-string<PersonalAccessToken> $tokenModel */
        $tokenModel = Config::get('auth.tokens.model', PersonalAccessToken::class);

        /** @var PersonalAccessToken|null $accessToken */
        $accessToken = $tokenModel::query()
            ->whereEqual('token', $hashedToken)
            ->whereGreaterThan('expires_at', Date::now()->toDateTimeString())
            ->first();

        if (! $accessToken) {
            return false;
        }

        /** @var class-string<User> $userModel */
        $userModel = Config::get('auth.users.model', User::class);

        if (strcasecmp(ltrim($accessToken->tokenableType, '\\'), ltrim($userModel, '\\')) !== 0) {
            return false;
        }

        /** @var User|null $user */
        $user = $userModel::find($accessToken->tokenableId);

        $validates = false;

        if ($user && method_exists($user, 'withAccessToken')) {
            $accessToken->lastUsedAt = Date::now();
            $tokenModel::query()
                ->whereEqual($accessToken->getModelKeyName(), $accessToken->getKey())
                ->update(['last_used_at' => $accessToken->lastUsedAt->toDateTimeString()]);

            $user->withAccessToken($accessToken);

            $this->setUser($user);

            $validates = true;
        }

        return $validates;
    }

    public function increaseAttempts(string $clientIp): void
    {
        $this->attemptCounter()->incrementCounter(
            $this->getAttemptKey($clientIp),
            (int) Config::get('auth.tokens.rate_limit.window', 300),
        );
    }

    public function getAttempts(string $clientIp): int
    {
        return $this->attemptCounter()->getCounter($this->getAttemptKey($clientIp));
    }

    public function resetAttempts(string $clientIp): void
    {
        $this->attemptCounter()->resetCounter($this->getAttemptKey($clientIp));
    }

    private function attemptCounter(): AtomicCounter
    {
        $store = Cache::store();

        if (! $store instanceof AtomicCounter) {
            throw new LogicException('Token authentication requires an atomic cache counter.');
        }

        return $store;
    }

    protected function getAttemptKey(string $clientIp): string
    {
        return sprintf('auth:token_attempts:%s', $clientIp);
    }
}
