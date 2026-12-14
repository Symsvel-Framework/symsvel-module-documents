<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image\Settings;

use Doctrine\DBAL\Connection;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\ImagePolicyCodec;
use SymSvel\Module\Settings\Service\SettingManager;

/** Internal persistence primitive; its callers must enforce developer access. */
final readonly class ImagePolicySettings
{
    public function __construct(private SettingManager $settings, private Connection $connection)
    {
    }

    /** @return array{policy:ImagePolicy,revision:string} */
    public function snapshot(): array
    {
        return $this->read(false);
    }

    /** A complete replacement guarded by the native persisted setting revision.
     * No partial writes; callers authorize before invoking this method.
     * @return array{policy:ImagePolicy,revision:string}
     */
    public function replace(ImagePolicy $policy, string $expectedRevision): array
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $expectedRevision)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        if ($this->connection->isTransactionActive() || !$this->connection->isAutoCommit()) {
            throw new \LogicException('documents.image_policy.independent_write_required');
        }
        return $this->connection->transactional(function () use ($policy, $expectedRevision): array {
            $current = $this->read(true);
            if (!hash_equals($current['revision'], $expectedRevision)) {
                throw new \DomainException('documents.image_policy.conflict');
            }
            $this->settings->set(ImagePolicyDefinitionProvider::KEY, ImagePolicyCodec::encode($policy));
            $this->settings->flush();
            return $this->read(false);
        });
    }

    /** @return array{policy:ImagePolicy,revision:string} */
    private function read(bool $lock): array
    {
        $key = ImagePolicyDefinitionProvider::KEY;
        $snapshot = $this->settings->currentSnapshot([$key], $lock);
        $value = $snapshot['values'][$key];
        if (!is_string($value)) {
            throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
        }
        return ['policy'=>ImagePolicyCodec::decode($value), 'revision'=>$snapshot['revision']];
    }
}
