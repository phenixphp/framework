<?php

declare(strict_types=1);

use Amp\Mysql\MysqlConfig;
use Amp\Mysql\MysqlConnectionPool;
use Amp\Postgres\PostgresConfig;
use Amp\Postgres\PostgresConnectionPool;
use Amp\Sql\SqlConnection;
use Amp\Sql\SqlTransaction;
use Phenix\Auth\AuthenticationToken;
use Phenix\Auth\Events\TokenCreated;
use Phenix\Auth\Events\TokenRefreshCompleted;
use Phenix\Auth\Exceptions\TokenRefreshConflict;
use Phenix\Auth\User;
use Phenix\Database\Constants\Connection;
use Phenix\Facades\Config;
use Phenix\Facades\Event;
use Phenix\Sqlite\SqliteConfig;
use Phenix\Util\Date;
use Tests\Auth\Internal\CustomPersonalAccessToken;
use Tests\Mocks\Database\MysqlConnectionPool as TestMysqlConnectionPool;
use Tests\Mocks\Database\Result;
use Tests\Mocks\Database\Statement;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\awaitAll;
use function Phenix\Sqlite\connect;

function tokenRotationConnection(string $driver, string $sqlitePath): SqlConnection
{
    return match ($driver) {
        'mysql' => new MysqlConnectionPool(MysqlConfig::fromString(getenv('AUTH_TEST_MYSQL_DSN'))),
        'postgresql' => new PostgresConnectionPool(PostgresConfig::fromString(getenv('AUTH_TEST_POSTGRES_DSN'))),
        'sqlite' => connect(SqliteConfig::fromPath($sqlitePath)->withBusyTimeout(5000)),
    };
}

it('allows exactly one rotation across independent connections and rolls back a failed replacement', function (string $driver, string|null $dsn): void {
    if ($dsn !== null && ! getenv($dsn)) {
        $this->markTestSkipped("Set {$dsn} to use a disposable integration database.");
    }

    Event::fake();
    Config::set('auth.tokens.model', CustomPersonalAccessToken::class);

    $path = tempnam(sys_get_temp_dir(), 'phenix-auth-');
    $writer = tokenRotationConnection($driver, $path);
    $competitor = tokenRotationConnection($driver, $path);
    $this->app->swap(Connection::default(), $writer);

    $writer->query('CREATE TABLE custom_access_tokens (
        id VARCHAR(36) PRIMARY KEY, tokenable_type VARCHAR(255) NOT NULL, tokenable_id INTEGER NOT NULL,
        name VARCHAR(255) NOT NULL UNIQUE, token VARCHAR(64) NOT NULL, abilities TEXT,
        last_used_at TIMESTAMP NULL, expires_at TIMESTAMP NOT NULL, created_at TIMESTAMP NOT NULL,
        updated_at TIMESTAMP NULL
    )');

    try {
        $user = new User();
        $user->id = 1;
        $old = $user->createToken('previous', ['posts.read']);
        $previous = CustomPersonalAccessToken::on($writer)->find($old->id());
        $user->withAccessToken($previous);
        $other = new User();
        $other->id = 1;
        $other->withAccessToken(CustomPersonalAccessToken::on($competitor)->find($old->id()));

        if ($driver === 'sqlite') {
            expect(fn () => $user->refreshToken('previous'))->toThrow(Error::class, 'UNIQUE constraint failed');
        } else {
            expect(fn () => $user->refreshToken('previous'))->toThrow(RuntimeException::class, 'Unable to persist the access token.');
        }
        expect(CustomPersonalAccessToken::find($old->id())->expiresAt->toDateTimeString())
            ->toBe($old->expiresAt()->toDateTimeString());
        expect(CustomPersonalAccessToken::query()->count())->toBe(1);

        expect(fn () => CustomPersonalAccessToken::on($writer)->transaction(function () use ($user, $old): void {
            $user->refreshToken('rolled-back');
            expect($user->currentAccessToken()->expiresAt->toDateTimeString())->toBe($old->expiresAt()->toDateTimeString());

            throw new RuntimeException('Roll back the outer transaction.');
        }))->toThrow(RuntimeException::class, 'Roll back the outer transaction.');
        expect(CustomPersonalAccessToken::query()->count())->toBe(1)
            ->and(CustomPersonalAccessToken::find($old->id())->expiresAt->toDateTimeString())
            ->toBe($old->expiresAt()->toDateTimeString());

        [$errors, $results] = awaitAll([
            async(fn () => $user->refreshToken('first')),
            async(fn () => $other->refreshToken('second')),
        ]);

        expect($results)->toHaveCount(1)
            ->and($errors)->toHaveCount(1)
            ->and(current($errors))->toBeInstanceOf(TokenRefreshConflict::class)
            ->and(CustomPersonalAccessToken::query()->count())->toBe(2);
        $replacement = current($results);
        expect($replacement)->toBeInstanceOf(AuthenticationToken::class)
            ->and(CustomPersonalAccessToken::find($replacement->id())->getAbilities())->toBe(['posts.read'])
            ->and(CustomPersonalAccessToken::find($old->id())->expiresAt->toDateTimeString())
            ->toBeLessThanOrEqual(Date::now()->toDateTimeString());

        expect(fn () => $user->refreshToken('retry'))->toThrow(TokenRefreshConflict::class);

        delay(0);
        Event::expect(TokenRefreshCompleted::class)->toBeDispatchedTimes(1);
        Event::expect(TokenCreated::class)->toBeDispatchedTimes(2);
    } finally {
        $writer->query('DROP TABLE custom_access_tokens');
        $writer->close();
        $competitor->close();
        unlink($path);
    }
})->with([
    'sqlite' => ['sqlite', null],
    'mysql' => ['mysql', 'AUTH_TEST_MYSQL_DSN'],
    'postgresql' => ['postgresql', 'AUTH_TEST_POSTGRES_DSN'],
]);

it('rolls back when the driver cannot confirm how many tokens were claimed', function (): void {
    $result = $this->createMock(Result::class);
    $result->expects($this->once())->method('getRowCount')->willReturn(null);

    $transaction = $this->createMock(SqlTransaction::class);
    $transaction->expects($this->once())->method('prepare')->willReturn(new Statement($result));
    $transaction->expects($this->once())->method('rollback');
    $transaction->expects($this->never())->method('commit');

    $connection = $this->createMock(TestMysqlConnectionPool::class);
    $connection->expects($this->once())->method('beginTransaction')->willReturn($transaction);
    $this->app->swap(Connection::default(), $connection);

    $user = new User();
    $user->id = 1;
    $previous = new CustomPersonalAccessToken();
    $previous->id = 'existing-token';
    $previous->expiresAt = Date::now()->addMinute();
    $user->withAccessToken($previous);

    expect(fn () => $user->refreshToken('replacement'))->toThrow(RuntimeException::class, 'Unable to confirm the access token rotation.');
});
