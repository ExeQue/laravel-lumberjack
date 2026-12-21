<?php

declare(strict_types=1);

use ExeQue\Lumberjack\Release\ComposerReleaseResolver;
use ExeQue\Lumberjack\Release\ComposerVersionReleaseResolver;
use ExeQue\Lumberjack\Release\FileReleaseResolver;
use ExeQue\Lumberjack\Release\GitReleaseResolver;
use ExeQue\Lumberjack\Release\StackReleaseResolver;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/lumberjack-git-'.bin2hex(random_bytes(4));
    mkdir($this->root.'/.git/refs/heads', recursive: true);
    $this->sha = str_repeat('a1b2c3d4e5', 4);
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->root)));

describe('the git release', function () {
    it('is the commit of the checked out branch', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root.'/.git/refs/heads/main', $this->sha."\n");

        expect((new GitReleaseResolver($this->root))->resolve())->toBe($this->sha);
    });

    it('reads a packed ref', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root.'/.git/packed-refs', "# pack-refs with: peeled\n{$this->sha} refs/heads/main\n");

        expect((new GitReleaseResolver($this->root))->resolve())->toBe($this->sha);
    });

    it('is the commit of a detached HEAD', function () {
        file_put_contents($this->root.'/.git/HEAD', $this->sha."\n");

        expect((new GitReleaseResolver($this->root))->resolve())->toBe($this->sha);
    });

    it('is nothing without a repository', function () {
        expect((new GitReleaseResolver(sys_get_temp_dir().'/nowhere-'.bin2hex(random_bytes(4))))->resolve())->toBeNull();
    });
});

describe('the branch', function () {
    it('is the branch checked out', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/release/2026.12\n");

        expect((new GitReleaseResolver($this->root))->branch())->toBe('release/2026.12');
    });

    it('is nothing on a detached HEAD or without a repository', function () {
        file_put_contents($this->root.'/.git/HEAD', $this->sha."\n");

        expect((new GitReleaseResolver($this->root))->branch())->toBeNull()
            ->and((new GitReleaseResolver(sys_get_temp_dir().'/nowhere-'.bin2hex(random_bytes(4))))->branch())->toBeNull();
    });
});

describe('the composer version release', function () {
    beforeEach(function () {
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/app', 'version' => '2026.12.5']));
    });

    it('is the version with its prefix on a release branch', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");

        expect((new ComposerVersionReleaseResolver($this->root))->resolve())->toBe('v2026.12.5')
            ->and((new ComposerVersionReleaseResolver($this->root, prefix: ''))->resolve())->toBe('2026.12.5');
    });

    it('is nothing on another branch, so the commit names the release', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main-old\n");
        file_put_contents($this->root.'/.git/refs/heads/main-old', $this->sha."\n");

        expect((new ComposerVersionReleaseResolver($this->root))->resolve())->toBeNull()
            ->and((new StackReleaseResolver(app(), $this->root, [ComposerVersionReleaseResolver::class, GitReleaseResolver::class]))->resolve())->toBe($this->sha);
    });

    it('takes the release branches given', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/production\n");

        expect((new ComposerVersionReleaseResolver($this->root, ['production']))->resolve())->toBe('v2026.12.5');
    });

    it('is the version on any checkout without branches', function () {
        file_put_contents($this->root.'/.git/HEAD', $this->sha."\n");

        expect((new ComposerVersionReleaseResolver($this->root, null))->resolve())->toBe('v2026.12.5')
            ->and((new ComposerVersionReleaseResolver($this->root))->resolve())->toBeNull();
    });

    it('is nothing without a version', function () {
        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/app']));

        expect((new ComposerVersionReleaseResolver($this->root))->resolve())->toBeNull();

        unlink($this->root.'/composer.json');

        expect((new ComposerVersionReleaseResolver($this->root))->resolve())->toBeNull();
    });
});

describe('the file release', function () {
    it('is the first line of a file relative to the app root', function () {
        file_put_contents($this->root.'/latest-release', "2026.11.3\nbuilt by ci\n");

        expect((new FileReleaseResolver($this->root, 'latest-release'))->resolve())->toBe('2026.11.3');
    });

    it('is nothing when the file is missing or empty', function () {
        file_put_contents($this->root.'/REVISION', "\n");

        expect((new FileReleaseResolver($this->root))->resolve())->toBeNull()
            ->and((new FileReleaseResolver($this->root, 'missing'))->resolve())->toBeNull();
    });
});

describe('the composer release', function () {
    it('is the commit vendor was installed from, or nothing', function () {
        $reference = Composer\InstalledVersions::getRootPackage()['reference'] ?? null;

        expect((new ComposerReleaseResolver())->resolve())->toBe(is_string($reference) && strlen($reference) >= 40 ? $reference : null);
    });
});

describe('the stack of resolvers', function () {
    it('gives the first release one of them finds', function () {
        file_put_contents($this->root.'/REVISION', 'from-the-file');
        $stack = new StackReleaseResolver(app(), $this->root, [
            GitReleaseResolver::class,
            [FileReleaseResolver::class, 'file' => 'missing'],
            FileReleaseResolver::class,
            FixedRelease::class,
        ]);

        expect($stack->resolve())->toBe('from-the-file');
    });

    it('names the release after the version on main by default, and the commit elsewhere', function () {
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/app', 'version' => '2026.12.5']));
        file_put_contents($this->root.'/.git/refs/heads/main', $this->sha."\n");
        file_put_contents($this->root.'/.git/refs/heads/development', $this->sha."\n");

        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/main\n");
        expect((new StackReleaseResolver(app(), $this->root))->resolve())->toBe('v2026.12.5');

        file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/development\n");
        expect((new StackReleaseResolver(app(), $this->root))->resolve())->toBe($this->sha);
    });

    it('is nothing when none of them finds one', function () {
        expect((new StackReleaseResolver(app(), $this->root, [GitReleaseResolver::class, [FileReleaseResolver::class, 'file' => 'missing']]))->resolve())->toBeNull();
    });
});

describe('the configured release', function () {
    it('tries a plain list in order', function () {
        file_put_contents($this->root.'/latest-release', 'from-the-file');
        config(['lumberjack.release' => null, 'lumberjack.base_path' => $this->root, 'lumberjack.release_resolver' => [
            GitReleaseResolver::class,
            [FileReleaseResolver::class, 'file' => 'latest-release'],
        ]]);
        app()->forgetInstance('lumberjack.release');

        expect(app('lumberjack.release'))->toBe('from-the-file');
    });

    it('makes the resolver with the parameters after the class', function () {
        file_put_contents($this->root.'/latest-release', 'abc123');
        config(['lumberjack.release' => null, 'lumberjack.base_path' => $this->root, 'lumberjack.release_resolver' => [FileReleaseResolver::class, 'file' => 'latest-release']]);
        app()->forgetInstance('lumberjack.release');

        expect(app('lumberjack.release'))->toBe('abc123');
    });

    it('comes from LUMBERJACK_RELEASE before the resolver', function () {
        config(['lumberjack.release' => 'v1.2.3']);
        app()->forgetInstance('lumberjack.release');

        expect(app('lumberjack.release'))->toBe('v1.2.3');
    });

    it('comes from the resolver when LUMBERJACK_RELEASE is empty', function () {
        config(['lumberjack.release' => null, 'lumberjack.release_resolver' => FixedRelease::class]);
        app()->forgetInstance('lumberjack.release');

        expect(app('lumberjack.release'))->toBe('from-the-deploy');
    });
});

final class FixedRelease implements ExeQue\Lumberjack\Contracts\ReleaseResolver
{
    public function resolve(): ?string
    {
        return 'from-the-deploy';
    }
}
