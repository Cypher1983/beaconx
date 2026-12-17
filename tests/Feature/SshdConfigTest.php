<?php

use WatchTowerX\BeaconX\Metrics\System\SshdConfig;

it('reports OpenSSH defaults for settings left unset', function () {
    expect(SshdConfig::parse("# all defaults\nUsePAM yes\n"))->toBe([
        'permit_root_login' => 'prohibit-password',
        'password_authentication' => true,
        'port' => 22,
    ]);
});

it('reads settings as sshd does', function () {
    $config = <<<'TXT'
        PermitRootLogin   yes   # temporarily
        passwordauthentication=no
        PORT 2222
        PermitRootLogin no
        Match User deploy
            PasswordAuthentication yes
        TXT;

    expect(SshdConfig::parse($config))->toBe([
        'permit_root_login' => 'yes',
        'password_authentication' => false,
        'port' => 2222,
    ]);
});

it('falls back to the default port for a port it cannot use', function () {
    expect(SshdConfig::parse("Port 99999\n")['port'])->toBe(22);
});

it('reads Include files in place, sorted, each up to its own Match', function () {
    $root = sys_get_temp_dir() . '/bx-ssh-' . uniqid();
    mkdir("{$root}/etc/ssh/sshd_config.d", 0o777, true);
    file_put_contents("{$root}/etc/ssh/sshd_config", "Include sshd_config.d/*.conf\nPasswordAuthentication yes\nPermitRootLogin yes\nMatch User deploy\nPort 2400\n");
    file_put_contents("{$root}/etc/ssh/sshd_config.d/50-cloud-init.conf", "PasswordAuthentication no\n");
    file_put_contents("{$root}/etc/ssh/sshd_config.d/10-port.conf", "Port 2200\nPort 2300\n");
    file_put_contents("{$root}/etc/ssh/sshd_config.d/20-match.conf", "Match Address 10.0.0.0/8\nPermitRootLogin no\n");

    try {
        expect(SshdConfig::readUnder($root))->toBe([
            // the included Match block ends with its file; the main file's value counts
            'permit_root_login' => 'yes',
            'password_authentication' => false,
            'port' => 2200,
        ]);
    } finally {
        (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($root);
    }
});

it('reads nothing without a readable sshd_config', function () {
    expect(SshdConfig::readUnder(sys_get_temp_dir() . '/bx-missing-' . uniqid()))->toBeNull();
});
