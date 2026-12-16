<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Documents\Image\ImagePolicy;
use SymSvel\Module\Documents\Image\Settings\ImagePolicySettings;

final readonly class BoImagePolicyController
{
    public function __construct(private BoAccessGate $access, private ImagePolicySettings $settings)
    {
    }

    #[Route('/apibo/documents/image-policy', name: 'symsvel_documents_image_policy_read', methods: ['GET'], format: 'json')]
    public function read(Request $request): JsonResponse
    {
        if (null !== $denied = $this->deny($request, 'list')) {
            return $denied;
        }
        try {
            return self::snapshot($this->settings->snapshot());
        } catch (\DomainException|\InvalidArgumentException) {
            return self::failure(503, 'image_policy_unavailable');
        }
    }

    #[Route('/apibo/documents/image-policy', name: 'symsvel_documents_image_policy_replace', methods: ['PUT'], format: 'json')]
    public function replace(Request $request): JsonResponse
    {
        if (null !== $denied = $this->deny($request, 'update')) {
            return $denied;
        }
        if (strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0])) !== 'application/json') {
            return self::failure(415, 'unsupported_media_type');
        }
        $raw = $request->getContent();
        if (strlen($raw) > 8192) {
            return self::failure(400, 'invalid_image_policy');
        }
        try {
            $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($input) || count($input) !== 2 || !is_array($input['policy'] ?? null)
                || !is_string($input['revision'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $input['revision'])) {
                throw new \InvalidArgumentException('documents.upload.invalid_image_policy');
            }
            $policy = ImagePolicy::fromArray($input['policy']);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::failure(400, 'invalid_image_policy');
        }
        try {
            return self::snapshot($this->settings->replace($policy, $input['revision']));
        } catch (\DomainException $error) {
            return $error->getMessage() === 'settings.module_managed.conflict'
                ? self::failure(409, 'image_policy_conflict')
                : self::failure(503, 'image_policy_unavailable');
        } catch (\InvalidArgumentException) {
            return self::failure(503, 'image_policy_unavailable');
        }
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $decision = $this->access->check($request, 'settings', $action);
        if (!$decision->allowed()) {
            return self::failure($decision->status, $decision->status === 401 ? 'unauthorized' : 'forbidden');
        }
        return $decision->roleCode === 'ROLE_DEV' ? null : self::failure(403, 'forbidden');
    }

    private static function snapshot(array $snapshot): JsonResponse
    {
        return self::reply(['data' => ['policy' => $snapshot['policy']->toArray(), 'revision' => $snapshot['revision']]], 200);
    }

    private static function failure(int $status, string $code): JsonResponse
    {
        return self::reply(['error' => ['code' => $code]], $status);
    }

    private static function reply(array $data, int $status): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');
        return $response;
    }
}
