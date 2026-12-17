<?php

namespace LaravelHarmony;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use SessionHandlerInterface;

/** Reads and writes the agreed session layout as plain JSON. */
abstract class SessionHandler implements SessionHandlerInterface
{
    /** @var array<string, true> IDs this request found in the store */
    protected array $found = [];

    protected ?Encrypter $encrypter = null;

    /**
     * With session.encrypt on, Laravel encrypts a session before saving it. It wraps the text in
     * PHP's serialization first, which Rust and Go cannot read, so store it without that.
     */
    public function encryptWith(Encrypter $encrypter): static
    {
        $this->encrypter = $encrypter;

        return $this;
    }

    /** The stored session, or null when it is missing or expired. */
    abstract protected function fetch(string $id): ?string;

    /** Store a session, replacing any session with this ID. */
    abstract protected function create(string $id, string $payload, ?string $userId): void;

    /** Store a session only if it is still there. */
    abstract protected function update(string $id, string $payload, ?string $userId): void;

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string
    {
        unset($this->found[$id]);

        $payload = $this->fetch($id);
        if ($payload === null) {
            return '';
        }
        $this->found[$id] = true;

        try {
            $payload = $this->encrypter ? $this->encrypter->decryptString($payload) : $payload;
        } catch (DecryptException) {
            $payload = '';
        }
        $json = json_encode($this->onlyValidTypes(json_decode($payload, true)));

        return $this->encrypter ? $this->encrypter->encrypt($json) : $json;
    }

    public function write(string $id, string $data): bool
    {
        $json = $this->encrypter ? $this->encrypter->decrypt($data) : $data;
        $login = json_decode($json, true)['_auth']['web']['id'] ?? null;
        $userId = is_string($login) ? $login : null;
        $payload = $this->encrypter ? $this->encrypter->encryptString($json) : $json;

        // A session another request destroyed, such as by logging out, must stay destroyed.
        if (isset($this->found[$id])) {
            $this->update($id, $payload, $userId);
        } else {
            $this->create($id, $payload, $userId);
            $this->found[$id] = true;
        }

        return true;
    }

    /**
     * Laravel reads these values without checking their types, so a malformed one would fail the request.
     *
     * @return array<mixed>
     */
    protected function onlyValidTypes(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }
        // Laravel would read the key "_auth.web" in place of "web" inside "_auth". Rust and Go would not.
        $data = array_filter($data, fn ($key) => ! preg_match('/^(_auth|_flash|_previous|errors)\./', $key), ARRAY_FILTER_USE_KEY);
        if (! is_string($data['_token'] ?? null)) {
            unset($data['_token']);
        }
        if (! is_string($data['_previous']['url'] ?? null)) {
            unset($data['_previous']);
        }
        if (! is_array($data['_flash']['old'] ?? null) || ! is_array($data['_flash']['new'] ?? null)) {
            unset($data['_flash']);
        } else {
            $data['_flash'] = ['old' => $this->onlyText($data['_flash']['old']), 'new' => $this->onlyText($data['_flash']['new'])];
        }
        if (array_key_exists('errors', $data)) {
            $bags = array_filter(
                is_array($data['errors']) ? $data['errors'] : [],
                fn ($bag) => is_array($bag['messages'] ?? null) && is_string($bag['format'] ?? null),
            );
            $data['errors'] = array_map(fn ($bag) => [
                'format' => $bag['format'],
                'messages' => array_map($this->onlyText(...), array_filter($bag['messages'], is_array(...))),
            ], $bags);
        }

        return $data;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    protected function onlyText(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }
}
