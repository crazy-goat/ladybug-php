<?php

declare(strict_types=1);

namespace Ladybug\Tests\Unit\Ffi;

use Ladybug\Connector\Ffi\ValueReader;
use Ladybug\Exception\ConnectorException;
use Ladybug\Type\Node;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ValueReaderTest extends TestCase
{
    /**
     * liblbug always returns the shape that the reader expects, so no query reaches this. The
     * extension throws a ConnectorException in the same place.
     *
     * @param array<string, mixed> $fields
     */
    #[TestWith([[]])]
    #[TestWith([['_NODES' => [1]]])]
    public function testAPathWithAnUnknownShapeIsAConnectorException(array $fields): void
    {
        $reader = (new \ReflectionClass(ValueReader::class))->newInstanceWithoutConstructor();

        $this->expectException(ConnectorException::class);
        (new \ReflectionMethod(ValueReader::class, 'pathMembers'))->invoke($reader, $fields, '_NODES', Node::class);
    }
}
