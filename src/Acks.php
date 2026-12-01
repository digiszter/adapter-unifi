<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

use SchoolOs\ModuleApi\Files\FileStore;

/**
 * The generation each network was last brought to and read back at, with the state read back then. A report carries a
 * network's acknowledgement only while the controller still shows that state: a change by hand drops it, and the next
 * desired state restores the network. Kept in the module's own directory (`acks.json`), so a report made by another
 * run still says what was applied; after a restore the host's generations are larger than any kept here.
 */
final class Acks
{
    private const FILE = 'acks.json';

    public function __construct(private readonly FileStore $files)
    {
    }

    /**
     * The fingerprint of a network's observed state: whether it is on, and its on-windows.
     *
     * @param list<array{0:int,1:int}> $windows
     */
    public static function state(bool $enabled, array $windows): string
    {
        return sha1((string) json_encode([$enabled, $windows]));
    }

    /** @return array<string,array{generation:int,state:string}> network id → its acknowledgement */
    public function all(): array
    {
        $file = $this->files->directory().'/'.self::FILE;
        $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $acks = [];
        foreach (is_array($decoded) ? $decoded : [] as $id => $ack) {
            if (is_array($ack) && is_int($ack['generation'] ?? null) && is_string($ack['state'] ?? null)) {
                $acks[(string) $id] = ['generation' => $ack['generation'], 'state' => $ack['state']];
            }
        }
        return $acks;
    }

    /** @param array<string,array{generation:int,state:string}> $acks */
    public function save(array $acks): void
    {
        $dir = $this->files->directory();
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('The adapter\'s directory cannot be created');
        }
        $tmp = $dir.'/'.self::FILE.'.'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, json_encode($acks, JSON_THROW_ON_ERROR)) === false || !rename($tmp, $dir.'/'.self::FILE)) {
            @unlink($tmp);
            throw new \RuntimeException('The adapter\'s acknowledgements cannot be written');
        }
    }
}
