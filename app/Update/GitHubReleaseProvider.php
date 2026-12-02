<?php

declare(strict_types=1);

namespace SecDesk\Update;

use RuntimeException;

/**
 * Reads private GitHub Releases. Token never leaves process memory into logs/audit/UI.
 */
final class GitHubReleaseProvider implements ReleaseProvider
{
    public function __construct(
        private readonly string $owner,
        private readonly string $repository,
        private readonly string $token,
        private readonly SecureDownloader $downloader = new SecureDownloader(),
        private readonly string $apiBase = 'https://api.github.com',
    ) {
        if ($this->owner === '' || $this->repository === '') {
            throw new RuntimeException('GitHub repository owner/name are required.');
        }
        if ($this->token === '') {
            throw new RuntimeException('GitHub read-only token is required for private releases.');
        }
        if (str_contains($this->token, "\n") || str_contains($this->token, "\r")) {
            throw new RuntimeException('Invalid GitHub token format.');
        }
    }

    public function getName(): string
    {
        return 'github';
    }

    public function listReleases(string $channel): array
    {
        $channel = ReleaseChannel::normalize($channel);
        $url = sprintf(
            '%s/repos/%s/%s/releases?per_page=30',
            rtrim($this->apiBase, '/'),
            rawurlencode($this->owner),
            rawurlencode($this->repository)
        );
        $json = $this->apiGet($url);
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException('GitHub releases response is invalid.');
        }
        $out = [];
        foreach ($data as $row) {
            if (!is_array($row) || !empty($row['draft'])) {
                continue;
            }
            $tag = (string) ($row['tag_name'] ?? '');
            $version = ltrim($tag, 'v');
            $releaseChannel = $this->channelFromTag($version, !empty($row['prerelease']));
            if (!ReleaseChannel::allows($channel, $releaseChannel)) {
                continue;
            }
            $rawAssets = is_array($row['assets'] ?? null) ? $row['assets'] : [];
            $assets = $this->mapAssets(array_values($rawAssets), $version);
            if ($assets === []) {
                continue;
            }
            $out[] = new ReleaseInfo(
                version: $version,
                channel: $releaseChannel,
                notes: (string) ($row['body'] ?? ''),
                publishedAt: (string) ($row['published_at'] ?? ''),
                source: 'github',
                assets: $assets,
                tag: $tag,
            );
        }
        return $out;
    }

    public function fetchBundle(ReleaseInfo $release, string $destinationDir): array
    {
        if (!is_dir($destinationDir) && !mkdir($destinationDir, 0750, true) && !is_dir($destinationDir)) {
            throw new RuntimeException('Unable to create staging directory.');
        }
        $packageUrl = $release->assets['package'] ?? null;
        $manifestUrl = $release->assets['manifest'] ?? null;
        $signatureUrl = $release->assets['signature'] ?? null;
        if (!is_string($packageUrl) || !is_string($manifestUrl) || !is_string($signatureUrl)) {
            throw new RuntimeException('Release is missing package/manifest/signature assets.');
        }
        $package = $destinationDir . '/SecDesk-' . $release->version . '.zip';
        $manifest = $destinationDir . '/manifest.json';
        $signature = $destinationDir . '/manifest.json.sig';
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/octet-stream',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];
        $this->downloader->download($packageUrl, $package, $headers, 'github.com');
        $this->downloader->download($manifestUrl, $manifest, $headers, 'github.com');
        $this->downloader->download($signatureUrl, $signature, $headers, 'github.com');
        return [
            'package' => $package,
            'manifest' => $manifest,
            'signature' => $signature,
        ];
    }

    private function apiGet(string $url): string
    {
        $tmp = sys_get_temp_dir() . '/secdesk-gh-' . bin2hex(random_bytes(4)) . '.json';
        try {
            $this->downloader->download($url, $tmp, [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ], 'github.com');
            $json = file_get_contents($tmp);
            if (!is_string($json)) {
                throw new RuntimeException('Empty GitHub API response.');
            }
            return $json;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @param list<mixed> $assets
     * @return array{package?:string,manifest?:string,signature?:string}
     */
    private function mapAssets(array $assets, string $version): array
    {
        $map = [];
        $packageName = 'SecDesk-' . $version . '.zip';
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $url = (string) ($asset['url'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }
            if ($name === $packageName) {
                $map['package'] = $url;
            } elseif ($name === 'manifest.json' || $name === 'SecDesk-' . $version . '.manifest.json') {
                $map['manifest'] = $url;
            } elseif (
                $name === 'manifest.json.sig'
                || $name === 'SecDesk-' . $version . '.manifest.json.sig'
            ) {
                $map['signature'] = $url;
            }
        }
        if (!isset($map['package'], $map['manifest'], $map['signature'])) {
            return [];
        }
        return $map;
    }

    private function channelFromTag(string $version, bool $prerelease): string
    {
        $lower = strtolower($version);
        if (str_contains($lower, 'alpha')) {
            return ReleaseChannel::ALPHA;
        }
        if (str_contains($lower, 'beta')) {
            return ReleaseChannel::BETA;
        }
        return $prerelease ? ReleaseChannel::BETA : ReleaseChannel::STABLE;
    }
}
