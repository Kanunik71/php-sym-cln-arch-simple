<?php

declare(strict_types=1);

namespace App\Infrastructure\Serializer;

use App\Application\Model\Common\ArrayableModelInterface;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Normalizes wire models through their declared `toArray()` contract instead of
 * reflecting public properties, so the HTTP response cannot drift from `toArray()`.
 */
final class ArrayableModelNormalizer implements NormalizerInterface
{
    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): array
    {
        if (!$object instanceof ArrayableModelInterface) {
            throw new InvalidArgumentException(sprintf('Expected an instance of "%s", got "%s".', ArrayableModelInterface::class, get_debug_type($object)));
        }

        return $object->toArray();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ArrayableModelInterface;
    }

    /**
     * @return array<class-string|'*'|'object'|string, bool|null>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [ArrayableModelInterface::class => true];
    }
}
