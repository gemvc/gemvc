<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Gemvc\Core\RedisManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class RedisManagerTest extends TestCase
{
    public function testRedisResponsesPreserveValuesAndHandleFailuresOrQueuedCommands(): void
    {
        if (!class_exists(Redis::class)) {
            require dirname(__DIR__, 2) . '/Fixtures/RedisResponseStub.php';
        }
        $redis = $this->createMock(Redis::class);
        $redis->method('set')->willReturnOnConsecutiveCalls(true, false, $redis);
        $redis->method('del')->willReturnOnConsecutiveCalls(2, false, $redis);
        $redis->method('ttl')->willReturnOnConsecutiveCalls(-2, false, $redis);
        $redis->method('hGetAll')->willReturnOnConsecutiveCalls(['name' => 'Ada'], false, $redis);
        $redis->method('zRange')->willReturnOnConsecutiveCalls(['member' => 1.5], false, $redis);

        $reflection = new ReflectionClass(RedisManager::class);
        $manager = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('redis')->setValue($manager, $redis);
        $reflection->getProperty('isConnected')->setValue($manager, true);

        $this->assertTrue($manager->set('key', 'value'));
        $this->assertSame(2, $manager->delete('key'));
        $this->assertSame(-2, $manager->ttl('key'));
        $this->assertSame(['name' => 'Ada'], $manager->hGetAll('key'));
        $this->assertSame(['member' => 1.5], $manager->zRange('key', 0, -1, true));
        for ($i = 0; $i < 2; $i++) {
            $this->assertFalse($manager->set('key', 'value'));
            $this->assertSame(0, $manager->delete('key'));
            $this->assertSame(-1, $manager->ttl('key'));
            $this->assertSame([], $manager->hGetAll('key'));
            $this->assertSame([], $manager->zRange('key', 0, -1, true));
        }
    }
}
