<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Serializer;

use App\Application\Model\Common\ArrayableModelInterface;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\SerializerInterface;

final class ArrayableModelNormalizerTest extends KernelTestCase
{
    public function testSerializerNormalizesArrayableModelsThroughToArray(): void
    {
        self::bootKernel();
        $serializer = static::getContainer()->get('serializer');
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        $model = new class implements ArrayableModelInterface {
            public string $leakedInternalProperty = 'must not reach the wire';

            /** @param array<string, mixed> $data */
            public static function fromArray(array $data): static
            {
                throw new LogicException('Not used in this test.');
            }

            /** @return array<string, mixed> */
            public function toArray(): array
            {
                return ['wireField' => 'value'];
            }
        };

        self::assertSame(
            '{"wireField":"value"}',
            $serializer->serialize($model, 'json'),
        );
    }
}
