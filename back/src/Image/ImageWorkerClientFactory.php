<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Trusted deployment configuration only. No implicit limits,
 * request parameters or worker launch while constructing the service.
 */
final class ImageWorkerClientFactory
{
    /** Environment variable names are deployment configuration, not settings. */
    public const ENVIRONMENT = [
        'maxPixels'=>'SYMSVEL_IMAGE_MAX_PIXELS',
        'maxWorkingBytes'=>'SYMSVEL_IMAGE_MAX_WORKING_BYTES',
        'maxOutputBytes'=>'SYMSVEL_IMAGE_MAX_OUTPUT_BYTES',
        'addressSpaceBytes'=>'SYMSVEL_IMAGE_ADDRESS_SPACE_BYTES',
        'cpuSeconds'=>'SYMSVEL_IMAGE_CPU_SECONDS',
        'wallSeconds'=>'SYMSVEL_IMAGE_WALL_SECONDS',
        'fileBytes'=>'SYMSVEL_IMAGE_FILE_BYTES',
        'timeoutSeconds'=>'SYMSVEL_IMAGE_TIMEOUT_SECONDS',
    ];

    /** Local development only. Production requires explicit deployment limits. */
    public const DEVELOPMENT = [
        'maxPixels'=>'24000000', 'maxWorkingBytes'=>'536870912',
        'maxOutputBytes'=>'16777216', 'addressSpaceBytes'=>'805306368',
        'cpuSeconds'=>'15', 'wallSeconds'=>'25', 'fileBytes'=>'16777216', 'timeoutSeconds'=>'30',
    ];

    /** @param array<string,string> $configuration Canonical positive decimal integers. */
    public static function create(string $storageRoot,array $configuration): ImageWorkerClient
    {
        if (array_keys($configuration) !== array_keys(self::ENVIRONMENT)) {
            throw self::unavailable();
        }
        $limits = [];
        foreach ($configuration as $name=>$value) {
            if (!is_string($value) || !preg_match('/\A[1-9][0-9]*\z/D',$value)
                || ($parsed = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])) === false) {
                throw self::unavailable();
            }
            $limits[$name] = $parsed;
        }
        try {
            return new ImageWorkerClient(
                $storageRoot,
                new ImageDecodeBudget($limits['maxPixels'],$limits['maxWorkingBytes']),
                new LinuxImageWorkerLimits($limits['addressSpaceBytes'],$limits['cpuSeconds'],$limits['wallSeconds'],$limits['fileBytes']),
                $limits['maxOutputBytes'],$limits['timeoutSeconds'],
            );
        } catch (\InvalidArgumentException $error) {
            throw self::unavailable();
        }
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('documents.upload.image_worker_limits_unavailable');
    }
}
