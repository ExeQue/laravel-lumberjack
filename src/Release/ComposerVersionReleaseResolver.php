<?php

declare(strict_types=1);

namespace ExeQue\Lumberjack\Release;

use ExeQue\Lumberjack\Contracts\ReleaseResolver;

/**
 * The version in the app's composer.json, with a prefix (`v2026.12.5`), while one of
 * the release branches is checked out. For apps that set the version before merging a
 * release and tag that merge: the release then matches the tag, even when the deploy
 * runs before the tag is pushed. On any other branch, where composer.json still holds
 * the last release's version, it gives nothing, so a commit resolver after it names
 * the release instead. Null without a version too.
 */
final class ComposerVersionReleaseResolver implements ReleaseResolver
{
    /**
     * @param  list<string>|null  $branches  the release branches; null for any checkout, also a detached HEAD or none
     */
    public function __construct(
        private readonly string $path,
        private readonly ?array $branches = ['main'],
        private readonly string $prefix = 'v',
    ) {
    }

    public function resolve(): ?string
    {
        if ($this->branches !== null && ! in_array((new GitReleaseResolver($this->path))->branch(), $this->branches, true)) {
            return null;
        }

        $file = rtrim($this->path, '/').'/composer.json';
        $composer = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $version = is_array($composer) ? ($composer['version'] ?? null) : null;

        // Capped at what Lumberjack stores.
        return is_string($version) && $version !== '' ? mb_substr($this->prefix.$version, 0, 64) : null;
    }
}
