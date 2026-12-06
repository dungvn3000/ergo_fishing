<?php

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;

/** FISHING_PROXIES: the rate limit sees the player's IP behind Cloudflare, and nobody else can claim one by header. */
final class ProxyTest extends CIUnitTestCase
{
    private function ip(string $remote, string $header, string $value): string
    {
        $config = new App();
        $r = new IncomingRequest($config, new SiteURI($config), null, new UserAgent());
        $r->setGlobal('server', ['REMOTE_ADDR' => $remote]);
        $r->setHeader($header, $value);
        return $r->getIPAddress();
    }

    protected function tearDown(): void
    {
        putenv('FISHING_PROXIES');
        parent::tearDown();
    }

    public function testCloudflare(): void
    {
        putenv('FISHING_PROXIES=cloudflare');
        $this->assertSame('8.8.8.8', $this->ip('104.16.1.2', 'CF-Connecting-IP', '8.8.8.8'));
        $this->assertSame('2001:db8::1', $this->ip('2606:4700::5', 'CF-Connecting-IP', '2001:db8::1'));
        $this->assertSame('9.9.9.9', $this->ip('9.9.9.9', 'CF-Connecting-IP', '8.8.8.8'), 'not from Cloudflare: header ignored');
    }

    public function testListAndOff(): void
    {
        putenv('FISHING_PROXIES=127.0.0.1, 10.0.0.0/8');
        $this->assertSame('8.8.8.8', $this->ip('127.0.0.1', 'X-Forwarded-For', '8.8.8.8, 10.0.0.2'));
        putenv('FISHING_PROXIES');
        $this->assertSame('127.0.0.1', $this->ip('127.0.0.1', 'X-Forwarded-For', '8.8.8.8'), 'unset: no proxy trusted');
    }
}
