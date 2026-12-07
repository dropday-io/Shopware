<?php declare(strict_types=1);

namespace Dropday\Shopware\Api;

/**
 * The outcome of one call to the Dropday API: either an HTTP response (status and decoded JSON
 * body) or a transport error (DNS, connection refused, timeout) without any response.
 */
final class DropdayResponse
{
    /**
     * @param array<mixed> $content
     */
    public function __construct(
        public readonly ?int $status,
        public readonly array $content = [],
        public readonly ?string $transportError = null,
    ) {
    }

    public static function transportError(string $message): self
    {
        return new self(null, [], $message);
    }

    public function isTransportError(): bool
    {
        return $this->transportError !== null;
    }

    public function isSuccessful(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /**
     * Whether Dropday refused the order because it already has an order with this external_id,
     * i.e. the order was sent before.
     *
     * Dropday documents a duplicate external_id as a 422 validation error on `external_id`
     * (https://docs.dropday.io/orders/docs/create/); a 409 Conflict counts the same. A 422
     * counts only when `external_id` is its only error and the message says the value is
     * already taken, so other validation errors still fail.
     */
    public function isDuplicateOrder(): bool
    {
        if ($this->status === 409) {
            return true;
        }

        if ($this->status !== 422) {
            return false;
        }

        $errors = $this->content['errors'] ?? null;
        if (!\is_array($errors) || array_keys($errors) !== ['external_id']) {
            return false;
        }

        foreach ((array) $errors['external_id'] as $message) {
            if (\is_string($message) && preg_match('/already|taken|exist|duplicate/i', $message)) {
                return true;
            }
        }

        return false;
    }

    public function reference(): ?string
    {
        $reference = $this->content['reference'] ?? null;

        return is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null;
    }

    /**
     * A short, human-readable description of what went wrong.
     */
    public function errorMessage(): string
    {
        if ($this->transportError !== null) {
            return 'Could not reach the Dropday API: ' . $this->transportError;
        }

        if ($this->status === 422) {
            return 'Dropday validation error: ' . json_encode($this->content['errors'] ?? $this->content, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        }

        $message = $this->content['message'] ?? $this->content['error'] ?? 'Unknown error';

        return sprintf('Dropday API error (%d): %s', (int) $this->status, \is_string($message) ? $message : json_encode($message));
    }
}
