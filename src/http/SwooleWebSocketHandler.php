<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Http\Request;

// Redis class comes from the phpredis extension
// @see https://github.com/phpredis/phpredis

// Check for OpenSwoole or Swoole extension
if (!extension_loaded('openswoole') && !extension_loaded('swoole')) {
    throw new \Exception('Neither OpenSwoole nor Swoole extensions are installed. Please install one with: pecl install openswoole');
}

// Create an interface to make IDE happy
interface WebSocketServerInterface
{
    /** @return mixed */
    public function tick(int $ms, callable $callback);
    /** @return mixed */
    public function push(int $fd, string $data, int $opcode = 1);
    public function isEstablished(int $fd): bool;
    /** @return mixed */
    public function close(int $fd);
}

/**
 * Class SwooleWebSocketHandler
 * Handles WebSocket connections using OpenSwoole/Swoole with advanced features:
 * - Connection tracking and management
 * - Rate limiting for messages
 * - Heartbeat mechanism
 * - Redis integration for scalability
 *
 * Requirements:
 * - OpenSwoole or Swoole extension
 * - Redis extension (optional, for scalability)
 *
 * @phpstan-type ConnectionData array{
 *     request?: Request,
 *     ip: string,
 *     time: int,
 *     last_activity: int,
 *     channels: array<int, string>,
 *     authenticated: bool,
 *     user_id?: int|string|null,
 *     role?: string|null,
 *     rate_limit?: array{message_count: int, window_start: int}
 * }
 */
class SwooleWebSocketHandler
{
    /** @var array<int, ConnectionData> */
    private array $connections = [];

    /** @var array<string, array<int, int>> */
    private array $channels = [];

    // Configuration settings
    private int $connectionTimeout = 300; // seconds
    private int $maxMessagesPerMinute = 60;
    private int $heartbeatInterval = 30; // seconds
    private bool $useRedis = false;
    private ?\Redis $redis = null;
    private string $redisPrefix = 'websocket:';

    // Rate limiting tracking
    /** @var array<int, array{count: int, window_start: int}> */
    private array $messageCounters = [];

    /**
     * Constructor with optional Redis configuration for scalability
     *
     * @param array<string, mixed> $config Configuration options
     */
    public function __construct(array $config = [])
    {
        if (isset($config['connectionTimeout']) && is_int($config['connectionTimeout'])) {
            $this->connectionTimeout = $config['connectionTimeout'];
        }

        if (isset($config['maxMessagesPerMinute']) && is_int($config['maxMessagesPerMinute'])) {
            $this->maxMessagesPerMinute = $config['maxMessagesPerMinute'];
        }

        if (isset($config['heartbeatInterval']) && is_int($config['heartbeatInterval'])) {
            $this->heartbeatInterval = $config['heartbeatInterval'];
        }

        // Initialize Redis if configured and the extension is available
        if (
            isset($config['redis'])
            && is_array($config['redis'])
            && !empty($config['redis']['enabled'])
            && extension_loaded('redis')
        ) {
            /** @var array<string, mixed> $redisConfig */
            $redisConfig = $config['redis'];
            $this->initRedis($redisConfig);
        }
    }

    /**
     * Initialize Redis connection
     *
     * @param array<string, mixed> $config
     */
    private function initRedis(array $config): void
    {
        try {
            if (!class_exists('Redis')) {
                throw new \Exception('Redis extension not installed');
            }

            $host = isset($config['host']) && is_string($config['host']) ? $config['host'] : '127.0.0.1';
            $port = isset($config['port']) && is_int($config['port']) ? $config['port'] : 6379;

            $this->redis = new \Redis();
            $this->redis->connect($host, $port);

            if (isset($config['password']) && is_string($config['password']) && $config['password'] !== '') {
                $this->redis->auth($config['password']);
            }

            if (isset($config['database']) && is_int($config['database'])) {
                $this->redis->select($config['database']);
            }

            if (isset($config['prefix']) && is_string($config['prefix'])) {
                $this->redisPrefix = $config['prefix'];
            }

            $this->useRedis = true;
        } catch (\Exception $e) {
            error_log('Redis connection failed: ' . $e->getMessage());
            $this->useRedis = false;
        }
    }

    /**
     * Register the heartbeat timer with the Swoole server
     *
     * @param object $server Either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server
     */
    public function registerHeartbeat(object $server): void
    {
        $this->checkServerCompatibility($server);

        $server->tick($this->heartbeatInterval * 1000, function () use ($server): void {
            $this->performHeartbeat($server);
        });

        // Also register a cleanup timer for expired connections
        $server->tick(60000, function () use ($server): void {
            $this->cleanupExpiredConnections($server);
        });
    }

    /**
     * Handle a new WebSocket connection
     *
     * @param object $server Either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server
     * @param object $request The HTTP request object
     */
    public function onOpen(object $server, object $request): void
    {
        $this->checkServerCompatibility($server);

        // Create a standard Request object for the handshake
        $httpRequest = new SwooleRequest($request);

        $fd = property_exists($request, 'fd') && is_int($request->fd) ? $request->fd : 0;
        $remoteAddr = 'unknown';
        if (property_exists($request, 'server') && is_array($request->server) && isset($request->server['remote_addr']) && is_string($request->server['remote_addr'])) {
            $remoteAddr = $request->server['remote_addr'];
        }

        // Initialize connection data
        $connectionData = [
            'request' => $httpRequest->request,
            'ip' => $remoteAddr,
            'time' => time(),
            'last_activity' => time(),
            'channels' => [],
            'authenticated' => false,
            'rate_limit' => [
                'message_count' => 0,
                'window_start' => time(),
            ],
        ];

        // Authenticate if possible
        if ($httpRequest->request->auth(['user', 'admin'])) {
            $userId = $httpRequest->request->userId();
            $userRole = $httpRequest->request->userRole();
            $connectionData['user_id'] = is_int($userId) ? $userId : null;
            $connectionData['role'] = is_string($userRole) ? $userRole : null;
            $connectionData['authenticated'] = true;
        }

        // Store connection info
        if ($this->useRedis) {
            $this->storeConnectionInRedis($fd, $connectionData);
        } else {
            $this->connections[$fd] = $connectionData;
        }

        // Send welcome message with heartbeat info
        $server->push($fd, $this->encodePayload([
            'action' => 'welcome',
            'heartbeat_interval' => $this->heartbeatInterval,
            'connection_id' => $fd,
            'authenticated' => $connectionData['authenticated'],
        ]));
    }

    /**
     * Handle WebSocket messages
     *
     * @param object $server Either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server
     * @param object $frame The WebSocket frame
     */
    public function onMessage(object $server, object $frame): void
    {
        $this->checkServerCompatibility($server);

        $fd = property_exists($frame, 'fd') && is_int($frame->fd) ? $frame->fd : 0;
        $rawData = property_exists($frame, 'data') && is_string($frame->data) ? $frame->data : '';

        // Update last activity time
        $this->updateLastActivity($fd);

        // Check rate limiting
        if (!$this->checkRateLimit($fd)) {
            $server->push($fd, $this->encodePayload([
                'success' => false,
                'error' => 'Rate limit exceeded. Please slow down.',
                'retry_after' => 60, // seconds
            ]));
            return;
        }

        // Parse message (typically JSON)
        $message = json_decode($rawData, true);
        if (!is_array($message) || !isset($message['action']) || !is_string($message['action'])) {
            $server->push($fd, $this->encodePayload([
                'success' => false,
                'error' => 'Invalid message format',
            ]));
            return;
        }

        // Handle heartbeat pong response
        if ($message['action'] === 'pong') {
            return;
        }

        // Convert to a Request-like structure
        $socketRequest = new Request();
        $socketRequest->requestMethod = 'SOCKET';

        $postData = [];
        if (isset($message['data']) && is_array($message['data'])) {
            foreach ($message['data'] as $k => $v) {
                $postData[(string) $k] = $v;
            }
        }

        // Set data based on message type
        switch ($message['action']) {
            case 'subscribe':
                $socketRequest->post = $postData;
                $this->handleSubscribe($server, $fd, $socketRequest);
                break;

            case 'message':
                $socketRequest->post = $postData;
                $this->handleMessage($server, $fd, $socketRequest);
                break;

            case 'unsubscribe':
                $socketRequest->post = $postData;
                $this->handleUnsubscribe($server, $fd, $socketRequest);
                break;

            default:
                $server->push($fd, $this->encodePayload([
                    'success' => false,
                    'error' => 'Unknown action: ' . $message['action'],
                ]));
        }
    }

    /**
     * Handle channel subscription
     *
     * @param \OpenSwoole\WebSocket\Server|\Swoole\WebSocket\Server $server
     */
    private function handleSubscribe(object $server, int $fd, Request $request): void
    {
        // Validate the subscription request
        if ($request->definePostSchema([
            'channel' => 'string',
            '?options' => 'array',
        ])) {
            $channel = $request->post['channel'] ?? '';
            if (!is_string($channel)) {
                return;
            }

            // Add to channel
            if ($this->useRedis) {
                $this->subscribeChannelRedis($fd, $channel);
            } else {
                if (!isset($this->channels[$channel])) {
                    $this->channels[$channel] = [];
                }

                $this->channels[$channel][] = $fd;
                if (isset($this->connections[$fd])) {
                    $this->connections[$fd]['channels'][] = $channel;
                }
            }

            // Send success response
            $server->push($fd, $this->encodePayload([
                'success' => true,
                'action' => 'subscribe',
                'channel' => $channel,
            ]));
        } else {
            // Send error response using Request's error handling
            $server->push($fd, $this->encodePayload([
                'success' => false,
                'error' => $request->error,
            ]));
        }
    }

    /**
     * Handle unsubscribe request
     *
     * @param \OpenSwoole\WebSocket\Server|\Swoole\WebSocket\Server $server
     */
    private function handleUnsubscribe(object $server, int $fd, Request $request): void
    {
        // Validate the unsubscribe request
        if ($request->definePostSchema([
            'channel' => 'string',
        ])) {
            $channel = $request->post['channel'] ?? '';
            if (!is_string($channel)) {
                return;
            }

            if ($this->useRedis) {
                $this->unsubscribeChannelRedis($fd, $channel);
            } else {
                // Remove from local channel list
                if (isset($this->channels[$channel])) {
                    $this->channels[$channel] = array_values(array_filter(
                        $this->channels[$channel],
                        static fn (int $client): bool => $client !== $fd
                    ));
                }

                // Remove from connection's channel list
                if (isset($this->connections[$fd])) {
                    $this->connections[$fd]['channels'] = array_values(array_filter(
                        $this->connections[$fd]['channels'],
                        static fn (string $chan): bool => $chan !== $channel
                    ));
                }
            }

            // Send success response
            $server->push($fd, $this->encodePayload([
                'success' => true,
                'action' => 'unsubscribe',
                'channel' => $channel,
            ]));
        } else {
            // Send error response
            $server->push($fd, $this->encodePayload([
                'success' => false,
                'error' => $request->error,
            ]));
        }
    }

    /**
     * Handle message broadcasting
     *
     * @param \OpenSwoole\WebSocket\Server|\Swoole\WebSocket\Server $server
     */
    private function handleMessage(object $server, int $fd, Request $request): void
    {
        // Validate the message
        if ($request->definePostSchema([
            'channel' => 'string',
            'message' => 'string',
            '?recipients' => 'array',
        ])) {
            $channel = $request->post['channel'] ?? '';
            $message = $request->post['message'] ?? '';
            if (!is_string($channel) || !is_string($message)) {
                return;
            }

            // Check if user has access to this channel
            if ($this->isSubscribedToChannel($fd, $channel)) {
                $recipients = $this->getChannelRecipients($channel);

                // Filter recipients if specified
                if (isset($request->post['recipients']) && !empty($request->post['recipients'])) {
                    $targetRecipients = $request->post['recipients'];
                    if (!is_array($targetRecipients)) {
                        return;
                    }
                    $recipients = array_filter(
                        $recipients,
                        static fn (int $recipient): bool => in_array($recipient, $targetRecipients, false)
                    );
                }

                // Broadcast message
                foreach ($recipients as $recipient) {
                    $server->push($recipient, $this->encodePayload([
                        'action' => 'message',
                        'channel' => $channel,
                        'sender' => $fd,
                        'message' => $message,
                        'time' => time(),
                    ]));
                }

                // Confirm message sent
                $server->push($fd, $this->encodePayload([
                    'success' => true,
                    'action' => 'message_sent',
                    'recipients_count' => count($recipients),
                ]));
            } else {
                $server->push($fd, $this->encodePayload([
                    'success' => false,
                    'error' => 'Not subscribed to channel',
                ]));
            }
        } else {
            // Send error response
            $server->push($fd, $this->encodePayload([
                'success' => false,
                'error' => $request->error,
            ]));
        }
    }

    /**
     * Handle connection close
     */
    public function onClose(object $server, mixed $fd): void
    {
        if (!is_int($fd)) {
            if (!is_numeric($fd)) {
                return;
            }
            $fd = (int) $fd;
        }

        if ($this->useRedis) {
            $this->removeConnectionFromRedis($fd);
        } else {
            // Remove from channels
            if (isset($this->connections[$fd])) {
                foreach ($this->connections[$fd]['channels'] as $channel) {
                    if (isset($this->channels[$channel])) {
                        $this->channels[$channel] = array_values(array_filter(
                            $this->channels[$channel],
                            static fn (int $client): bool => $client !== $fd
                        ));
                    }
                }

                // Clean up connection
                unset($this->connections[$fd]);
                unset($this->messageCounters[$fd]);
            }
        }
    }

    /**
     * Perform heartbeat check on all connections
     *
     * @param object $server Either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server
     */
    private function performHeartbeat(object $server): void
    {
        $this->checkServerCompatibility($server);

        $connections = $this->useRedis ? $this->getAllConnectionsFromRedis() : $this->connections;

        foreach ($connections as $fd => $connection) {
            // Skip if connection is already closed
            if (!$server->isEstablished($fd)) {
                continue;
            }

            // Send ping message
            try {
                $server->push($fd, $this->encodePayload([
                    'action' => 'ping',
                    'time' => time(),
                ]));
            } catch (\Exception $e) {
                // Connection might be broken, close it
                $server->close($fd);
            }
        }
    }

    /**
     * Clean up expired connections
     *
     * @param object $server Either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server
     */
    private function cleanupExpiredConnections(object $server): void
    {
        $this->checkServerCompatibility($server);

        $now = time();
        $connections = $this->useRedis ? $this->getAllConnectionsFromRedis() : $this->connections;

        foreach ($connections as $fd => $connection) {
            // Check if connection has timed out
            if (($now - $connection['last_activity']) > $this->connectionTimeout) {
                if ($server->isEstablished($fd)) {
                    // Send timeout message before closing
                    try {
                        $server->push($fd, $this->encodePayload([
                            'action' => 'timeout',
                            'message' => 'Connection timed out due to inactivity',
                        ]));
                        $server->close($fd);
                    } catch (\Exception $e) {
                        // Connection already broken, just close it
                        $server->close($fd);
                    }
                }
            }
        }
    }

    /**
     * Check if rate limit is exceeded
     */
    private function checkRateLimit(int $fd): bool
    {
        $now = time();

        if ($this->useRedis) {
            return $this->checkRateLimitRedis($fd, $now);
        }

        // Initialize counter if needed
        if (!isset($this->messageCounters[$fd])) {
            $this->messageCounters[$fd] = [
                'count' => 0,
                'window_start' => $now,
            ];
        }

        // Reset counter if window has passed
        if (($now - $this->messageCounters[$fd]['window_start']) > 60) {
            $this->messageCounters[$fd] = [
                'count' => 0,
                'window_start' => $now,
            ];
        }

        // Increment counter
        $this->messageCounters[$fd]['count']++;

        // Check if limit exceeded
        return $this->messageCounters[$fd]['count'] <= $this->maxMessagesPerMinute;
    }

    /**
     * Update last activity time for connection
     */
    private function updateLastActivity(int $fd): void
    {
        $now = time();

        if ($this->useRedis) {
            $this->updateLastActivityRedis($fd, $now);
        } elseif (isset($this->connections[$fd])) {
            $this->connections[$fd]['last_activity'] = $now;
        }
    }

    /**
     * Check if connection is subscribed to channel
     */
    private function isSubscribedToChannel(int $fd, string $channel): bool
    {
        if ($this->useRedis) {
            return $this->isSubscribedToChannelRedis($fd, $channel);
        }

        return isset($this->connections[$fd])
            && in_array($channel, $this->connections[$fd]['channels'], true);
    }

    /**
     * Get all recipients for a channel
     *
     * @return array<int, int>
     */
    private function getChannelRecipients(string $channel): array
    {
        if ($this->useRedis) {
            return $this->getChannelRecipientsRedis($channel);
        }

        return $this->channels[$channel] ?? [];
    }

    /*---------------------------
     * Redis Integration Methods
     *---------------------------*/

    /**
     * Store connection data in Redis
     *
     * @param ConnectionData $data
     */
    private function storeConnectionInRedis(int $fd, array $data): void
    {
        if (!$this->redis) {
            return;
        }

        $key = $this->redisPrefix . 'connection:' . $fd;
        $this->redis->hMSet($key, [
            'ip' => $data['ip'],
            'time' => (string) $data['time'],
            'last_activity' => (string) $data['last_activity'],
            'authenticated' => $data['authenticated'] ? '1' : '0',
            'user_id' => isset($data['user_id']) ? (string) $data['user_id'] : '',
            'role' => $data['role'] ?? '',
            'channels' => $this->encodePayload($data['channels']),
        ]);

        // Set expiration to avoid memory leaks
        $this->redis->expire($key, $this->connectionTimeout * 2);
    }

    /**
     * Get connection data from Redis
     *
     * @return ConnectionData|null
     */
    private function getConnectionFromRedis(int $fd): ?array
    {
        if (!$this->redis) {
            return null;
        }

        $key = $this->redisPrefix . 'connection:' . $fd;
        $data = $this->redis->hGetAll($key);

        if (!is_array($data) || empty($data)) {
            return null;
        }

        $rawChannels = $data['channels'] ?? '[]';
        $decodedChannels = json_decode($rawChannels, true);
        $channels = [];
        if (is_array($decodedChannels)) {
            foreach ($decodedChannels as $ch) {
                if (is_string($ch)) {
                    $channels[] = $ch;
                }
            }
        }

        return [
            'ip' => $data['ip'] ?? 'unknown',
            'time' => isset($data['time']) && is_numeric($data['time']) ? (int) $data['time'] : 0,
            'last_activity' => isset($data['last_activity']) && is_numeric($data['last_activity']) ? (int) $data['last_activity'] : 0,
            'authenticated' => ($data['authenticated'] ?? '') === '1',
            'user_id' => $data['user_id'] ?? null,
            'role' => $data['role'] ?? null,
            'channels' => $channels,
        ];
    }

    /**
     * Get all connections from Redis
     *
     * @return array<int, ConnectionData>
     */
    private function getAllConnectionsFromRedis(): array
    {
        if (!$this->redis) {
            return [];
        }

        $connections = [];
        $keys = $this->redis->keys($this->redisPrefix . 'connection:*');
        if (!is_array($keys)) {
            return [];
        }

        foreach ($keys as $key) {
            $fd = (int) str_replace($this->redisPrefix . 'connection:', '', $key);
            $data = $this->getConnectionFromRedis($fd);
            if ($data !== null) {
                $connections[$fd] = $data;
            }
        }

        return $connections;
    }

    /**
     * Remove connection from Redis
     */
    private function removeConnectionFromRedis(int $fd): void
    {
        // Local binding: later helper calls are impure and PHPStan cannot prove $this->redis stays non-null.
        $redis = $this->redis;
        if ($redis === null) {
            return;
        }

        // Get channels first to clean up
        $data = $this->getConnectionFromRedis($fd);
        if ($data !== null && !empty($data['channels'])) {
            foreach ($data['channels'] as $channel) {
                $this->unsubscribeChannelRedis($fd, $channel);
            }
        }

        // Delete connection data
        $key = $this->redisPrefix . 'connection:' . $fd;
        $redis->del($key);

        // Clean up rate limit data
        $rateKey = $this->redisPrefix . 'rate:' . $fd;
        $redis->del($rateKey);
    }

    /**
     * Subscribe to channel in Redis
     */
    private function subscribeChannelRedis(int $fd, string $channel): void
    {
        if (!$this->redis) {
            return;
        }

        // Add FD to channel set
        $channelKey = $this->redisPrefix . 'channel:' . $channel;
        $this->redis->sAdd($channelKey, (string) $fd);

        // Add channel to connection's channel list
        $data = $this->getConnectionFromRedis($fd);
        if ($data !== null) {
            if (!in_array($channel, $data['channels'], true)) {
                $data['channels'][] = $channel;
                $this->storeConnectionInRedis($fd, $data);
            }
        }
    }

    /**
     * Unsubscribe from channel in Redis
     */
    private function unsubscribeChannelRedis(int $fd, string $channel): void
    {
        if (!$this->redis) {
            return;
        }

        // Remove FD from channel set
        $channelKey = $this->redisPrefix . 'channel:' . $channel;
        $this->redis->sRem($channelKey, (string) $fd);

        // Remove channel from connection's channel list
        $data = $this->getConnectionFromRedis($fd);
        if ($data !== null) {
            $data['channels'] = array_values(array_filter(
                $data['channels'],
                static fn (string $c): bool => $c !== $channel
            ));
            $this->storeConnectionInRedis($fd, $data);
        }
    }

    /**
     * Check if subscribed to channel in Redis
     */
    private function isSubscribedToChannelRedis(int $fd, string $channel): bool
    {
        if (!$this->redis) {
            return false;
        }

        $channelKey = $this->redisPrefix . 'channel:' . $channel;
        return (bool) $this->redis->sIsMember($channelKey, (string) $fd);
    }

    /**
     * Get channel recipients from Redis
     *
     * @return array<int, int>
     */
    private function getChannelRecipientsRedis(string $channel): array
    {
        if (!$this->redis) {
            return [];
        }

        $channelKey = $this->redisPrefix . 'channel:' . $channel;
        $members = $this->redis->sMembers($channelKey);
        if (!is_array($members)) {
            return [];
        }

        // Convert string FDs to integers
        $result = [];
        foreach ($members as $member) {
            if (is_numeric($member)) {
                $result[] = (int) $member;
            }
        }
        return $result;
    }

    /**
     * Update last activity in Redis
     */
    private function updateLastActivityRedis(int $fd, int $time): void
    {
        if (!$this->redis) {
            return;
        }

        $key = $this->redisPrefix . 'connection:' . $fd;
        $this->redis->hSet($key, 'last_activity', (string) $time);

        // Refresh expiration
        $this->redis->expire($key, $this->connectionTimeout * 2);
    }

    /**
     * Check rate limit in Redis
     */
    private function checkRateLimitRedis(int $fd, int $now): bool
    {
        if (!$this->redis) {
            return true;
        }

        $key = $this->redisPrefix . 'rate:' . $fd;
        $windowKey = $key . ':window';

        // Check if window key exists
        $windowStart = $this->redis->get($windowKey);
        $windowStartInt = is_numeric($windowStart) ? (int) $windowStart : 0;
        if ($windowStartInt === 0) {
            // Set new window
            $this->redis->set($windowKey, (string) $now);
            $this->redis->expire($windowKey, 120); // 2 minutes (longer than window for cleanup)
            $windowStartInt = $now;
        }

        // Reset if window has passed
        if (($now - $windowStartInt) > 60) {
            $this->redis->set($windowKey, (string) $now);
            $this->redis->set($key, '1');
            $this->redis->expire($key, 120);
            $this->redis->expire($windowKey, 120);
            return true;
        }

        // Increment counter
        $count = $this->redis->incr($key);
        $this->redis->expire($key, 120);

        // Check if limit exceeded
        return is_int($count) && $count <= $this->maxMessagesPerMinute;
    }

    /**
     * Encode an array payload as JSON string safely.
     *
     * @param array<int|string, mixed> $payload
     */
    private function encodePayload(array $payload): string
    {
        $encoded = json_encode($payload);
        return is_string($encoded) ? $encoded : '{}';
    }

    /**
     * Helper method to check if a server object is compatible
     *
     * @param object $server The server object to check
     * @phpstan-assert \OpenSwoole\WebSocket\Server|\Swoole\WebSocket\Server $server
     * @throws \Exception If server is not compatible
     */
    private function checkServerCompatibility(object $server): void
    {
        $isOpenSwoole = $server instanceof \OpenSwoole\WebSocket\Server;
        $isSwoole = $server instanceof \Swoole\WebSocket\Server;

        if (!$isOpenSwoole && !$isSwoole) {
            throw new \Exception('Server must be either OpenSwoole\WebSocket\Server or Swoole\WebSocket\Server');
        }
    }
}
