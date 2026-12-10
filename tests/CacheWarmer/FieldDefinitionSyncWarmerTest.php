<?php

declare(strict_types=1);

namespace CoolMS\Field\Bundle\Tests\CacheWarmer;

use CoolMS\Core\Service\DataFormat;
use CoolMS\Entity\Factory\EntityFactoryFactoryInterface;
use CoolMS\Entity\Factory\EntityFactoryInterface;
use CoolMS\Entity\Registry\EntityAliasRegistry;
use CoolMS\Field\Bundle\CacheWarmer\FieldDefinitionSyncWarmer;
use CoolMS\Field\Bundle\Config\DirectoryFieldConfigProvider;
use CoolMS\Field\Bundle\Tests\Fixture\AliasedEntity;
use CoolMS\Field\Doctrine\EntityFieldNamesResolverInterface;
use CoolMS\Field\Entity\Definition;
use CoolMS\Field\Repository\DefinitionRepositoryInterface;
use FilesystemIterator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The warmer refreshes the rows it owns and, since 2026-09-24, never deletes one:
 * the deletion side of its ownership contract (#1981) is
 * UndeclaredDefinitionPrunerTest's, run by an explicit command.
 *
 * The upsert side has always had one: a `system: true` row is rebuilt from YAML on
 * every warmup and a user-owned row is left alone. The delete side had none, so a
 * row whose YAML was removed stayed forever -- `vfs_node.publiclyAccessible` sat
 * unowned from `Version20260521000002` until `schema:sync` built a generated column
 * from it. These pin the deletion rule and, just as importantly, the three cases it
 * must NOT reach.
 *
 * `DirectoryFieldConfigProvider` is the REAL one over a temporary project dir, not a
 * double: what counts as "declared" is the on-disk glob it performs, and a stubbed
 * config array would let the prune agree with a rule the loader does not actually
 * apply. The YAML files below are what a module ships.
 */
final class FieldDefinitionSyncWarmerTest extends TestCase
{
    private const string ALIAS = 'vfs_node';

    private string $projectDir;
    private DefinitionRepositoryInterface&MockObject $repository;

    /** @var array<string, true> */
    private array $nativeFields = [];

    /**
     * A marked row no YAML declares any more stays through a warm-up: deleting it
     * is `coolms:field:prune-undeclared`'s, an explicit step (2026-09-24).
     */
    public function testAWarmUpNeverDeletes(): void
    {
        $orphan = $this->definition('publiclyAccessible', system: true);
        $this->declareField('title');
        $this->givenExisting($this->definition('title', system: true), $orphan);

        $this->repository->expects(self::never())->method('delete');

        $this->warmer()->warmUp('/tmp/cache');
    }

    /** A declared field is refreshed, never removed. */
    public function testKeepsSystemRowStillDeclaredByYaml(): void
    {
        $this->declareField('title');
        $this->givenExisting($this->definition('title', system: true));

        $this->repository->expects(self::never())->method('delete');
        $this->repository->expects(self::once())->method('save');

        $this->warmer()->warmUp('/tmp/cache');
    }

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/warmer-' . uniqid('', true);
        mkdir($this->projectDir . '/config/modules', 0o777, true);
        $this->repository = $this->createMock(DefinitionRepositoryInterface::class);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->projectDir)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->projectDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->projectDir);
    }

    /** Writes the field YAML a module ships, which is what "declared" means. */
    private function declareField(string $fieldName, string $module = 'content'): void
    {
        $dir = sprintf('%s/config/modules/%s/fields/%s', $this->projectDir, $module, self::ALIAS);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents(
            $dir . '/' . $fieldName . '.yaml',
            sprintf("label: '%s'\ntype: text\n", ucfirst($fieldName)),
        );
    }

    private function givenExisting(Definition ...$definitions): void
    {
        $this->repository->method('findByEntityAlias')->willReturn($definitions);
    }

    private function definition(string $name, bool $system): Definition
    {
        $fd = new Definition();
        $fd->entityAlias = self::ALIAS;
        $fd->name = $name;
        $fd->type = 'text';
        if ($system) {
            $fd->options['system'] = true;
        }

        return $fd;
    }

    private function warmer(): FieldDefinitionSyncWarmer
    {
        $resolver = $this->createStub(EntityFieldNamesResolverInterface::class);
        $resolver->method('resolve')->willReturnCallback(fn (): array => $this->nativeFields);

        $factory = $this->createStub(EntityFactoryInterface::class);
        $factory->method('create')->willReturnCallback(
            /** @param array<string, mixed>|string $data */
            fn (array|string $data, ?DataFormat $format = null, array $context = []): Definition => $this->definition(is_array($data) ? (string) $data['name'] : '', system: false),
        );
        $factoryFactory = $this->createStub(EntityFactoryFactoryInterface::class);
        $factoryFactory->method('get')->willReturn($factory);

        return new FieldDefinitionSyncWarmer(
            new EntityAliasRegistry([AliasedEntity::class => self::ALIAS]),
            new DirectoryFieldConfigProvider($this->projectDir),
            $this->repository,
            $factoryFactory,
            $resolver,
            new NullLogger(),
        );
    }
}
