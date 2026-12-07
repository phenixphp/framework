<?php

declare(strict_types=1);

namespace Phenix\Auth;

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

        /** @var PersonalAccessToken|null $accessToken */
        $accessToken = PersonalAccessToken::query()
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

        $accessToken->lastUsedAt = Date::now();
        $accessToken->save();

        /** @var User|null $user */
        $user = $userModel::find($accessToken->tokenableId);

        $validates = false;

        if ($user && method_exists($user, 'withAccessToken')) {
            $user->withAccessToken($accessToken);

            $this->setUser($user);

            $validates = true;
        }

        return $validates;
    }

    public function increaseAttempts(string $clientIp): void
    {
        $key = $this->getAttemptKey($clientIp);

        Cache::set(
            $key,
            $this->getAttempts($clientIp) + 1,
            Date::now()->addSeconds(
                (int) (Config::get('auth.tokens.rate_limit.window', 300))
            )
        );
    }

    public function getAttempts(string $clientIp): int
    {
        $key = $this->getAttemptKey($clientIp);

        return (int) Cache::get($key, fn (): int => 0);
    }

    public function resetAttempts(string $clientIp): void
    {
        $key = $this->getAttemptKey($clientIp);

        Cache::delete($key);
    }

    protected function getAttemptKey(string $clientIp): string
    {
        return sprintf('auth:token_attempts:%s', $clientIp);
    }
}
