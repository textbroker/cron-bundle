<?php

declare(strict_types=1);

namespace MH1\CronBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaValidator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What doctrine:schema:validate --skip-sync checks in an application that uses the bundle.
 */
final class MappingTest extends KernelTestCase
{
    public function testMappingIsValid(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        self::assertSame([], new SchemaValidator($entityManager)->validateMapping());
    }
}
