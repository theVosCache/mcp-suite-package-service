<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Service\Server\SocketPath;

beforeEach(function (): void {
    $this->user = temporaryFolder();
    $this->checkout = temporaryFolder();
    mkdir($this->checkout.'/.git');
});

it('keeps the socket in the home\'s run folder outside the dev build', function (string $environment): void {
    expect(SocketPath::resolve('demo', '/x/home', 'demo.sock', $environment, $this->user, $this->checkout))->toBe('/x/home/run/demo.sock');
})->with(['production', 'testing', 'development']);

it('puts the dev build\'s socket in ~/.dev/<tool>/, wherever the home is', function (): void {
    expect(SocketPath::resolve('demo', '/a/very/deep/checkout/storage/demo', 'demo.sock', 'local', $this->user, $this->checkout))
        ->toBe($this->user.'/.dev/demo/demo.sock');
});

it('gives a worktree its own socket, named with a hash of its path', function (): void {
    $git = temporaryFolder();
    mkdir($git.'/worktrees/feature', 0700, true);
    file_put_contents($git.'/worktrees/feature/commondir', "../..\n");
    $worktree = temporaryFolder();
    file_put_contents($worktree.'/.git', "gitdir: {$git}/worktrees/feature\n");

    $path = SocketPath::resolve('demo', '/x/home', 'demo.sock', 'local', $this->user, $worktree);

    expect($path)->toBe($this->user.'/.dev/demo/demo-'.substr(sha1((string) realpath($worktree)), 0, 8).'.sock')
        ->and(SocketPath::resolve('demo', '/x/home', 'demo.sock', 'local', $this->user, $worktree))->toBe($path);
});

it('treats a submodule checkout (a .git file without commondir) as the main checkout', function (): void {
    $git = temporaryFolder();
    $submodule = temporaryFolder();
    file_put_contents($submodule.'/.git', "gitdir: {$git}\n");

    expect(SocketPath::resolve('demo', '/x/home', 'demo.sock', 'local', $this->user, $submodule))->toBe($this->user.'/.dev/demo/demo.sock');
});

it('reads a relative gitdir from the checkout', function (): void {
    $worktree = temporaryFolder();
    mkdir($worktree.'/../'.basename($worktree).'-git/wt', 0700, true);
    file_put_contents($worktree.'/../'.basename($worktree).'-git/wt/commondir', '..');
    file_put_contents($worktree.'/.git', 'gitdir: ../'.basename($worktree)."-git/wt\n");
    $GLOBALS['__temporaryFolders'][] = $worktree.'-git';

    expect(SocketPath::resolve('demo', '/x/home', 'demo.sock', 'local', $this->user, $worktree))->toContain('/.dev/demo/demo-');
});

it('falls back to the home\'s run folder when there is no user home', function (): void {
    expect(SocketPath::resolve('demo', '/x/home', 'demo.sock', 'local', null, $this->checkout))->toBe('/x/home/run/demo.sock');
});
