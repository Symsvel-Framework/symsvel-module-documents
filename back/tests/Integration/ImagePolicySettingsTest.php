<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Documents\Controller\BoImagePolicyController;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\Settings\ImagePolicyDefinitionProvider;
use SymSvel\Module\Documents\Image\Settings\ImagePolicySettings;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class ImagePolicySettingsTest extends TestCase
{
    public function testRealPersistenceAndDedicatedAuthorization(): void
    {
        $key = ImagePolicyDefinitionProvider::KEY;
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(Setting::class))->getFileName())], true);
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        try {
            (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
            $doctrine = $this->createMock(ManagerRegistry::class);
            $doctrine->method('getManagerForClass')->with(Setting::class)->willReturn($em);
            $registry = new SettingRegistry(['provider' => new ImagePolicyDefinitionProvider()], ['provider' => 'documents']);
            $definition = $registry->get($key);
            self::assertNotNull($definition);
            self::assertTrue($definition->moduleManaged);
            self::assertFalse($definition->editable);
            self::assertFalse($definition->public);
            self::assertFalse($definition->blocking);
            $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('documents-settings-test'));
            // Simulate the already synchronized native row; no fixture Settings implementation.
            $em->persist(new Setting($key));
            $em->flush();
            $settings = new ImagePolicySettings($manager);
            $initial = $settings->snapshot();
            self::assertSame((new ImagePolicy())->toArray(), $initial['policy']->toArray());
            $gate = $this->createMock(BoAccessGate::class);
            $gate->method('check')->willReturnCallback(static function (Request $request, string $resource, string $action): BoAccessDecision {
                self::assertSame('settings', $resource);
                self::assertSame($request->isMethod('GET') ? 'list' : 'update', $action);
                return match ($request->headers->get('X-Test-Role')) {
                    'ROLE_DEV' => new BoAccessDecision(200, 1, 'ROLE_DEV'),
                    'ROLE_ADMIN' => new BoAccessDecision(200, 2, 'ROLE_ADMIN'),
                    'denied' => new BoAccessDecision(403),
                    default => new BoAccessDecision(401),
                };
            });
            $controller = new BoImagePolicyController($gate, $settings);
            $policy = new ImagePolicy(maxWidth: 5000, coverMaxWidth: 2560);
            $payload = ['policy' => $policy->toArray(), 'revision' => $initial['revision']];
            $request = static fn (string $method, string $role, array $data = []) => Request::create(
                '/apibo/documents/image-policy', $method, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TEST_ROLE' => $role],
                content: json_encode($data, JSON_THROW_ON_ERROR),
            );
            foreach (['' => 401, 'denied' => 403, 'ROLE_ADMIN' => 403] as $role => $status) {
                self::assertSame($status, $controller->read($request('GET', $role))->getStatusCode());
                self::assertSame($status, $controller->replace($request('PUT', $role, $payload))->getStatusCode());
            }
            self::assertSame($initial['revision'], $settings->snapshot()['revision']);
            $response = $controller->read($request('GET', 'ROLE_DEV'));
            self::assertSame(200, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame($initial['revision'], json_decode($response->getContent(), true, 8, JSON_THROW_ON_ERROR)['data']['revision']);
            self::assertSame(400, $controller->replace($request('PUT', 'ROLE_DEV', ['policy'=>[], 'revision'=>$initial['revision']]))->getStatusCode());
            $legacy = $payload;
            unset($legacy['policy']['coverMaxWidth']);
            self::assertSame(400, $controller->replace($request('PUT', 'ROLE_DEV', $legacy))->getStatusCode());
            self::assertSame(200, $controller->replace($request('PUT', 'ROLE_DEV', $payload))->getStatusCode());
            $em->clear();
            $updated = $settings->snapshot();
            self::assertSame($policy->toArray(), $updated['policy']->toArray());
            self::assertNotSame($initial['revision'], $updated['revision']);
            self::assertSame(409, $controller->replace($request('PUT', 'ROLE_DEV', $payload))->getStatusCode());
            self::assertSame($updated['revision'], $settings->snapshot()['revision']);
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testPolicyDefinitionLabelsAreTranslated(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $catalogue = Yaml::parseFile(dirname(__DIR__, 2).'/src/translations/documents.'.$locale.'.yaml');
            foreach (['documents.image_policy.label', 'documents.image_policy.description'] as $key) {
                self::assertIsString($catalogue[$key] ?? null);
                self::assertNotSame('', trim($catalogue[$key]));
            }
        }
    }
}
