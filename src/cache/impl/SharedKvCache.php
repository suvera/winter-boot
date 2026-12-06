<?php
declare(strict_types=1);

namespace dev\winterframework\cache\impl;

use dev\winterframework\util\SerializationUtil;
use dev\winterframework\cache\Cache;
use dev\winterframework\cache\CacheConfiguration;
use dev\winterframework\cache\ValueRetrievalException;
use dev\winterframework\cache\ValueWrapper;
use dev\winterframework\exception\IllegalStateException;
use dev\winterframework\io\kv\KvTemplate;
use dev\winterframework\util\log\Wlf4p;
use Throwable;
use dev\winterframework\exception\code\CacheError;

class SharedKvCache implements Cache {
    use Wlf4p;

    public function __construct(
        protected KvTemplate $client,
        protected string $name,
        protected ?CacheConfiguration $config = null
    ) {
        if (is_null($this->config)) {
            $this->config = new CacheConfiguration();
        }
    }

    public function clear(): void {
        try {
            $this->client->delAll($this->name);
        } catch (Throwable $e) {
            self::logException($e);
        }
    }

    public function evict(string $key): bool {
        try {
            return $this->client->del($this->name, $key);
        } catch (Throwable $e) {
            self::logException($e);
        }
        return false;
    }

    public function has(string $key): bool {
        try {
            return $this->client->has($this->name, $key);
        } catch (Throwable $e) {
            self::logException($e);
        }
        return false;
    }

    public function get(string $key): ValueWrapper {
        $data = null;
        try {
            $data = $this->client->get($this->name, $key);
            if (!is_null($data)) {
                $data = SerializationUtil::unserialize($data);
            }
        } catch (Throwable $e) {
            self::logException($e);
        }
        return is_null($data) ? SimpleValueWrapper::$NULL_VALUE : new SimpleValueWrapper($data);
    }

    public function getOrProvide(string $key, callable $valueProvider): ValueWrapper {
        // WB-005: get() never returns null; inspect the wrapped value.
        $cached = $this->get($key);
        if ($cached->get() !== null) {
            return $cached;
        }
        try {
            $value = $valueProvider();
            if (!is_null($value)) {
                $this->put($key, $value);
                return new SimpleValueWrapper($value);
            }
        } catch (Throwable $e) {
            throw new ValueRetrievalException('Provider to cache value is failed for "'
                . $key . '"', 0, $e
            );
        }
        return SimpleValueWrapper::$NULL_VALUE;
    }

    public function getAsType(string $key, string $class): ?object {
        $value = $this->get($key);
        if ($value->get() === null) {
            return null;
        }
        if ($value->get() instanceof $class) {
            return $value->get();
        } else {
            throw new IllegalStateException('value in cache is not of type "'
                . $class . '" for key "' . $key . '"'
            )->withWinterErrorCode(CacheError::VALUE_TYPE_MISMATCH);
        }
    }

    public function getName(): string {
        return $this->name;
    }

    public function getNativeCache(): object {
        return $this;
    }

    public function invalidate(): bool {
        $this->clear();
        return true;
    }

    protected function calcTtl(): int {
        $ttl = 0;
        if ($this->config->expireAfterWriteMs > 0) {
            $ttl = intval(ceil($this->config->expireAfterWriteMs / 1000));
        }

        return $ttl;
    }

    public function put(string $key, mixed $value): void {
        if (is_null($value)) {
            return;
        }
        $ttl = $this->calcTtl();

        $value = serialize($value);
        try {
            $this->client->put($this->name, $key, $value, $ttl);
        } catch (Throwable $e) {
            self::logException($e);
        }
    }

    public function putIfAbsent(string $key, mixed $value): ValueWrapper {
        if (is_null($value)) {
            return SimpleValueWrapper::$NULL_VALUE;
        }
        $ttl = $this->calcTtl();
        $stored = serialize($value);

        try {
            // WB-005: return the logical value, never serialization bytes.
            if ($this->client->putIfNot($this->name, $key, $stored, $ttl)) {
                return new SimpleValueWrapper($value);
            }
        } catch (Throwable $e) {
            self::logException($e);
            return new SimpleValueWrapper($value);
        }
        return $this->get($key);
    }

}