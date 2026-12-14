<?php

declare(strict_types=1);

namespace SymSvel\Module\Documents\Image;

/**
 * @internal Conservative orientation-neutral AVIF subset, not a HEIF decoder.
 * All item/property tables are bounded and use the existing cursor budget.
 * Reject unqualified properties even when not associated with the primary.
 */
final class AvifNeutralProperties
{
    private const MAX_ENTRIES = 256;
    private const SAFE_PROPERTIES = ['ispe', 'pixi', 'av1C', 'colr', 'auxC', 'pasp', 'clli', 'mdcv', 'cclv'];

    /** @return array<int,bool> item ID => hidden flag */
    public function items(ImageContainerCursor $c, int $left): array
    {
        $head = $this->take($c, $left, 4);
        $version = ord($head[0]);
        if ($version > 1 || substr($head, 1) !== "\0\0\0") {
            throw new \UnexpectedValueException();
        }
        $count = $this->integer($c, $left, $version === 0 ? 2 : 4);
        $this->count($count);
        $items = [];
        for ($i = 0; $i < $count; ++$i) {
            [$type, $length] = self::box($c, $left);
            $left -= 8 + $length;
            if ($type !== 'infe') {
                throw new \UnexpectedValueException();
            }
            $head = $this->take($c, $length, 4);
            $version = ord($head[0]);
            $flags = ord($head[3]);
            if (!in_array($version, [2,3], true) || substr($head, 1, 2) !== "\0\0" || $flags > 1) {
                throw new \UnexpectedValueException();
            }
            $id = $this->integer($c, $length, $version === 2 ? 2 : 4);
            $protection = $this->integer($c, $length, 2);
            // Reject Exif, MIME/XMP, grid, overlay and unknown items rather
            // than inferring that they do not affect the displayed image.
            if ($id === 0 || isset($items[$id]) || $protection !== 0
                || $this->take($c, $length, 4) !== 'av01' || $length < 1) {
                throw new \UnexpectedValueException();
            }
            $c->skip($length - 1);
            if ($c->take(1) !== "\0") {
                throw new \UnexpectedValueException();
            }
            $items[$id] = $flags === 1;
        }
        if ($left !== 0) {
            throw new \UnexpectedValueException();
        }
        return $items;
    }

    /** @return array{array<int,string>,array<int,list<int>>} */
    public function properties(ImageContainerCursor $c, int $left): array
    {
        [$type, $length] = self::box($c, $left);
        $left -= 8 + $length;
        if ($type !== 'ipco') {
            throw new \UnexpectedValueException();
        }
        $properties = [];
        while ($length > 0) {
            [$property, $payload] = self::box($c, $length);
            $length -= 8 + $payload;
            if (!in_array($property, self::SAFE_PROPERTIES, true) || $payload === 0) {
                // In particular irot, imir, clap and unknown properties.
                throw new \UnexpectedValueException();
            }
            $this->count(count($properties) + 1);
            if ($property === 'auxC') {
                // Only the standard AVIF alpha auxiliary type is qualified.
                $alpha = "urn:mpeg:mpegB:cicp:systems:auxiliary:alpha\0";
                if ($payload !== 4 + strlen($alpha) || $this->take($c, $payload, 4) !== "\0\0\0\0"
                    || $this->take($c, $payload, 32) !== substr($alpha, 0, 32)
                    || $this->take($c, $payload, strlen($alpha) - 32) !== substr($alpha, 32)) {
                    throw new \UnexpectedValueException();
                }
            } elseif ($property === 'pasp') {
                // A non-square pixel aspect ratio changes presentation.
                if ($payload !== 8) {
                    throw new \UnexpectedValueException();
                }
                $ratio = unpack('Nhorizontal/Nvertical', $c->take(8));
                if ($ratio['horizontal'] === 0 || $ratio['horizontal'] !== $ratio['vertical']) {
                    throw new \UnexpectedValueException();
                }
                $payload = 0;
            }
            $c->skip($payload);
            $properties[count($properties) + 1] = $property;
        }

        // Qualify a single association table following the property container.
        [$type, $length] = self::box($c, $left);
        $left -= 8 + $length;
        if ($type !== 'ipma' || $left !== 0) {
            throw new \UnexpectedValueException();
        }
        $head = $this->take($c, $length, 4);
        $version = ord($head[0]);
        $flags = ord($head[3]);
        if ($version > 1 || substr($head, 1, 2) !== "\0\0" || $flags > 1) {
            throw new \UnexpectedValueException();
        }
        $count = $this->integer($c, $length, 4);
        $this->count($count);
        $associations = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = $this->integer($c, $length, $version === 0 ? 2 : 4);
            $size = $this->integer($c, $length, 1);
            $this->count($size);
            if ($id === 0 || isset($associations[$id])) {
                throw new \UnexpectedValueException();
            }
            $indices = [];
            for ($j = 0; $j < $size; ++$j) {
                $index = $this->integer($c, $length, $flags === 0 ? 1 : 2)
                    & ($flags === 0 ? 0x7F : 0x7FFF);
                if (!isset($properties[$index]) || in_array($index, $indices, true)) {
                    throw new \UnexpectedValueException();
                }
                $indices[] = $index;
            }
            $associations[$id] = $indices;
        }
        if ($length !== 0) {
            throw new \UnexpectedValueException();
        }
        return [$properties, $associations];
    }

    /** @return array<int,int> alpha item ID => referenced primary ID */
    public function references(ImageContainerCursor $c, int $left): array
    {
        $head = $this->take($c, $left, 4);
        $version = ord($head[0]);
        if ($version > 1 || substr($head, 1) !== "\0\0\0") {
            throw new \UnexpectedValueException();
        }
        $idBytes = $version === 0 ? 2 : 4;
        $references = [];
        while ($left > 0) {
            [$type, $length] = self::box($c, $left);
            $left -= 8 + $length;
            if ($type !== 'auxl' || $length !== 2 * $idBytes + 2) {
                throw new \UnexpectedValueException();
            }
            $from = $this->integer($c, $length, $idBytes);
            $count = $this->integer($c, $length, 2);
            $to = $this->integer($c, $length, $idBytes);
            if ($count !== 1 || $from === 0 || $to === 0 || isset($references[$from])) {
                throw new \UnexpectedValueException();
            }
            $this->count(count($references) + 1);
            $references[$from] = $to;
        }
        return $references;
    }

    public function qualifies(?int $primary, array $items, array $properties, array $associations, array $references): bool
    {
        if ($primary === null || !isset($items[$primary]) || $items[$primary]
            || count($items) > 2 || count($items) !== count($associations)
            || count($references) !== count($items) - 1) {
            return false;
        }
        foreach ($items as $id => $hidden) {
            if (!isset($associations[$id])) {
                return false;
            }
            $types = array_map(static fn (int $index): string => $properties[$index], $associations[$id]);
            if (count($types) !== count(array_unique($types)) || !in_array('ispe', $types, true)
                || !in_array('av1C', $types, true)) {
                return false;
            }
            $alpha = in_array('auxC', $types, true);
            if ($id === $primary ? ($alpha || isset($references[$id]))
                : (!$alpha || ($references[$id] ?? null) !== $primary)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{string,int} */
    public static function box(ImageContainerCursor $c, int $parentRemaining): array
    {
        if ($parentRemaining < 8 || $parentRemaining > $c->remaining()) {
            throw new \UnexpectedValueException();
        }
        $header = $c->take(8);
        $size = unpack('N', $header)[1];
        if ($size < 8 || $size > $parentRemaining) {
            throw new \UnexpectedValueException();
        }
        return [substr($header, 4, 4), $size - 8];
    }

    private function take(ImageContainerCursor $c, int &$left, int $length): string
    {
        if ($length < 1 || $length > $left) {
            throw new \UnexpectedValueException();
        }
        $left -= $length;
        return $c->take($length);
    }

    private function integer(ImageContainerCursor $c, int &$left, int $length): int
    {
        return unpack(match ($length) {1 => 'C', 2 => 'n', 4 => 'N'}, $this->take($c, $left, $length))[1];
    }

    private function count(int $count): void
    {
        if ($count < 1 || $count > self::MAX_ENTRIES) {
            throw new \UnexpectedValueException();
        }
    }
}
