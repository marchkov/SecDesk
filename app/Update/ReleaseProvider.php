<?php

declare(strict_types=1);

namespace SecDesk\Update;

interface ReleaseProvider
{
    public function getName(): string;

    /**
     * @return list<ReleaseInfo>
     */
    public function listReleases(string $channel): array;

    /**
     * Download or resolve package artifacts into $destinationDir.
     * Returns local paths: package zip, manifest json, signature file.
     *
     * @return array{package:string,manifest:string,signature:string}
     */
    public function fetchBundle(ReleaseInfo $release, string $destinationDir): array;
}
