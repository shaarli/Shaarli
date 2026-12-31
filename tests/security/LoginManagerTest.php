<?php

namespace Shaarli\Security;

use Psr\Log\LoggerInterface;
use Shaarli\FakeConfigManager;
use Shaarli\TestCase;

/**
 * Test coverage for LoginManager
 */
class LoginManagerTest extends TestCase
{
    /** @var FakeConfigManager Configuration Manager instance */
    protected $configManager = null;

    /** @var LoginManager Login Manager instance */
    protected $loginManager = null;

    /** @var SessionManager Session Manager instance */
    protected $sessionManager = null;

    /** @var string Banned IP filename */
    protected $banFile = 'sandbox/ipbans.php';

    /** @var string Log filename */
    protected $logFile = 'sandbox/shaarli.log';

    /** @var array Simulates the $_COOKIE array */
    protected $cookie = [];

    /** @var array Simulates the $GLOBALS array */
    protected $globals = [];

    /** @var array Simulates the $_SERVER array */
    protected $server = [];

    /** @var array Simulates the $_SESSION array */
    protected $session = [];

    /** @var string Advertised client IP address */
    protected $clientIpAddress = '10.1.47.179';

    /** @var string Local client IP address */
    protected $ipAddr = '127.0.0.1';

    /** @var string Trusted proxy IP address */
    protected $trustedProxy = '10.1.1.100';

    /** @var string User login */
    protected $login = 'johndoe';

    /** @var string User password */
    protected $password = 'IC4nHazL0g1n?';

    /** @var string Hash of the salted user password */
    protected $passwordHash = '';

    /** @var string Salt used by hash functions */
    protected $salt = '669e24fa9c5a59a613f98e8e38327384504a4af2';

    /** @var CookieManager */
    protected $cookieManager;

    /** @var BanManager */
    protected $banManager;

    /**
     * Prepare or reset test resources
     */
    protected function setUp(): void
    {
        if (file_exists($this->banFile)) {
            unlink($this->banFile);
        }

        $this->passwordHash = sha1($this->password . $this->login . $this->salt);

        $this->configManager = new FakeConfigManager([
            'credentials.login' => $this->login,
            'credentials.hash' => $this->passwordHash,
            'credentials.salt' => $this->salt,
            'resource.ban_file' => $this->banFile,
            'resource.log' => $this->logFile,
            'security.ban_after' => 2,
            'security.ban_duration' => 3600,
            'security.trusted_proxies' => [$this->trustedProxy],
            'ldap.host' => '',
        ]);

        $this->cookie = [];
        $this->session = [];

        $this->cookieManager = $this->createMock(CookieManager::class);
        $this->cookieManager->method('getCookieParameter')->willReturnCallback(function (string $key) {
            return $this->cookie[$key] ?? null;
        });
        // session_regenerate_id() cannot run in CLI tests (no active session), stub it out
        // the session array is passed by reference so assertions see what LoginManager writes through the manager
        $args = [&$this->session, $this->configManager, 'session_path'];
        $this->sessionManager = new class (...$args) extends SessionManager {
            public function regenerateId(bool $deleteOldSession = false): bool
            {
                return true;
            }
        };
        $this->banManager = $this->createMock(BanManager::class);
        $this->loginManager = new LoginManager(
            $this->configManager,
            $this->sessionManager,
            $this->cookieManager,
            $this->banManager,
            $this->createMock(LoggerInterface::class)
        );
        $this->server['REMOTE_ADDR'] = $this->ipAddr;
    }

    /**
     * Record a failed login attempt
     */
    public function testHandleFailedLogin(): void
    {
        $this->banManager->expects(static::exactly(2))->method('handleFailedAttempt');
        $this->banManager->method('isBanned')->willReturn(true);

        $this->loginManager->handleFailedLogin($this->server);
        $this->loginManager->handleFailedLogin($this->server);

        static::assertFalse($this->loginManager->canLogin($this->server));
    }

    /**
     * Record a failed login attempt - IP behind a trusted proxy
     */
    public function testHandleFailedLoginBehindTrustedProxy()
    {
        $server = [
            'REMOTE_ADDR' => $this->trustedProxy,
            'HTTP_X_FORWARDED_FOR' => $this->ipAddr,
        ];

        $this->banManager->expects(static::exactly(2))->method('handleFailedAttempt');
        $this->banManager->method('isBanned')->willReturn(true);

        $this->loginManager->handleFailedLogin($server);
        $this->loginManager->handleFailedLogin($server);

        $this->assertFalse($this->loginManager->canLogin($server));
    }

    /**
     * Record a failed login attempt - IP behind a trusted proxy but not forwarded
     */
    public function testHandleFailedLoginBehindTrustedProxyNoIp()
    {
        $server = [
            'REMOTE_ADDR' => $this->trustedProxy,
        ];
        $this->loginManager->handleFailedLogin($server);
        $this->loginManager->handleFailedLogin($server);
        $this->assertTrue($this->loginManager->canLogin($server));
    }

    /**
     * Nothing to do
     */
    public function testHandleSuccessfulLogin()
    {
        $this->assertTrue($this->loginManager->canLogin($this->server));

        $this->loginManager->handleSuccessfulLogin($this->server);
        $this->assertTrue($this->loginManager->canLogin($this->server));
    }

    /**
     * Erase failure records after successfully logging in from this IP
     */
    public function testHandleSuccessfulLoginAfterFailure()
    {
        $this->loginManager->handleFailedLogin($this->server);
        $this->assertTrue($this->loginManager->canLogin($this->server));

        $this->loginManager->handleSuccessfulLogin($this->server);
        $this->loginManager->handleFailedLogin($this->server);
        $this->assertTrue($this->loginManager->canLogin($this->server));
    }

    /**
     * The IP is not banned
     */
    public function testCanLoginIpNotBanned()
    {
        $this->assertTrue($this->loginManager->canLogin($this->server));
    }

    /**
     * Generate a token depending on the user credentials and client IP
     */
    public function testGenerateStaySignedInToken()
    {
        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);

        $this->assertEquals(
            sha1($this->passwordHash . $this->clientIpAddress . $this->salt),
            $this->loginManager->getStaySignedInToken()
        );
    }

    /**
     * Generate a token depending on the user credentials with session protected disabled
     */
    public function testGenerateStaySignedInTokenSessionProtectionDisabled()
    {
        $this->configManager->set('security.session_protection_disabled', true);
        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);

        $this->assertEquals(
            sha1($this->passwordHash . $this->salt),
            $this->loginManager->getStaySignedInToken()
        );
    }

    /**
     * Check user login - Shaarli has not yet been configured
     */
    public function testCheckLoginStateNotConfigured()
    {
        $configManager = new FakeConfigManager([
            'resource.ban_file' => $this->banFile,
        ]);
        $loginManager = new LoginManager(
            $configManager,
            $this->sessionManager,
            $this->cookieManager,
            $this->banManager,
            $this->createMock(LoggerInterface::class)
        );
        $loginManager->checkLoginState('');

        $this->assertFalse($loginManager->isLoggedIn());
    }

    /**
     * Check user login - the client cookie does not match the server token
     */
    public function testCheckLoginStateStaySignedInWithInvalidToken()
    {
        // simulate a previous login
        $this->sessionManager->storeLoginInfo($this->clientIpAddress);
        // tripwire: without a username, the empty() assertion below proves storeLoginInfo() did not re-run
        unset($this->session['username']);
        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);
        $this->cookie[CookieManager::STAY_SIGNED_IN] = 'nope';

        $this->loginManager->checkLoginState($this->clientIpAddress);

        $this->assertTrue($this->loginManager->isLoggedIn());
        $this->assertTrue(empty($this->session['username']));
    }

    /**
     * Check user login - the client cookie matches the server token
     */
    public function testCheckLoginStateStaySignedInWithValidToken()
    {
        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);
        $this->cookie[CookieManager::STAY_SIGNED_IN] = $this->loginManager->getStaySignedInToken();

        $this->loginManager->checkLoginState($this->clientIpAddress);

        $this->assertTrue($this->loginManager->isLoggedIn());
        $this->assertEquals($this->login, $this->session['username']);
        $this->assertEquals($this->clientIpAddress, $this->session['ip']);
    }

    /**
     * Check user login - the session has expired
     */
    public function testCheckLoginStateSessionExpired()
    {
        // simulate a previous login
        $this->sessionManager->storeLoginInfo($this->clientIpAddress);
        $this->session['expires_on'] = time() - 100;

        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);

        $this->loginManager->checkLoginState($this->clientIpAddress);

        $this->assertFalse($this->loginManager->isLoggedIn());
    }

    /**
     * Check user login - the remote client IP has changed
     */
    public function testCheckLoginStateClientIpChanged()
    {
        // simulate a previous login
        $this->sessionManager->storeLoginInfo($this->clientIpAddress);

        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);

        $this->loginManager->checkLoginState('10.7.157.98');

        $this->assertFalse($this->loginManager->isLoggedIn());
    }

    /**
     * Check user login - the session is bound to different credentials,
     * e.g. after a password change or from another Shaarli installation
     * sharing the same session storage
     */
    public function testCheckLoginStateOtherCredentials()
    {
        // simulate a previous login on this installation
        $this->sessionManager->storeLoginInfo($this->clientIpAddress);

        $this->loginManager->checkLoginState($this->clientIpAddress);
        $this->assertTrue($this->loginManager->isLoggedIn());

        // simulate a password change or another installation's credentials
        $this->configManager->set('credentials.hash', sha1('newpassword' . $this->login . $this->salt));

        $this->loginManager->checkLoginState($this->clientIpAddress);
        $this->assertFalse($this->loginManager->isLoggedIn());
        $this->assertArrayNotHasKey('instance', $this->session);
    }

    /**
     * Check user login - stay-signed-in logging in a session not bound to this
     * installation renews it and drops the CSRF tokens previously generated for it
     */
    public function testStaySignedInDropsPreviousTokens()
    {
        // simulate a session whose ID and CSRF tokens are known to an attacker
        $this->session['tokens'] = ['plantedtoken' => 1];

        $this->loginManager->generateStaySignedInToken($this->clientIpAddress);
        $this->cookie[CookieManager::STAY_SIGNED_IN] = $this->loginManager->getStaySignedInToken();

        $this->loginManager->checkLoginState($this->clientIpAddress);

        $this->assertTrue($this->loginManager->isLoggedIn());
        $this->assertArrayNotHasKey('plantedtoken', $this->session['tokens']);
        $this->assertTrue($this->sessionManager->hasValidInstance());
    }

    /**
     * Check user credentials - wrong login supplied
     */
    public function testCheckCredentialsWrongLogin()
    {
        $this->assertFalse(
            $this->loginManager->checkCredentials($this->server, 'b4dl0g1n', $this->password)
        );
    }

    /**
     * Check user credentials - wrong password supplied
     */
    public function testCheckCredentialsWrongPassword()
    {
        $this->assertFalse(
            $this->loginManager->checkCredentials($this->server, $this->login, 'b4dp455wd')
        );
    }

    /**
     * Check user credentials - wrong login and password supplied
     */
    public function testCheckCredentialsWrongLoginAndPassword()
    {
        $this->assertFalse(
            $this->loginManager->checkCredentials($this->server, 'b4dl0g1n', 'b4dp455wd')
        );
    }

    /**
     * Check user credentials - correct login and password supplied
     */
    public function testCheckCredentialsGoodLoginAndPassword()
    {
        $this->assertTrue(
            $this->loginManager->checkCredentials($this->server, $this->login, $this->password)
        );
    }

    /**
     * Check user credentials - the logged IP is the resolved client IP, not the raw identifier
     */
    public function testCheckCredentialsLogsResolvedIp(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('info')->with(
            static::callback(function (string $line) {
                return str_contains($line, '- 10.9.8.7 - Login failed for user ');
            })
        );

        $realBanManager = new BanManager(
            [$this->trustedProxy],
            2,
            3600,
            $this->banFile,
            $this->createMock(LoggerInterface::class)
        );
        $loginManager = new LoginManager(
            $this->configManager,
            $this->sessionManager,
            $this->cookieManager,
            $realBanManager,
            $logger
        );

        $server = [
            'REMOTE_ADDR' => $this->trustedProxy,
            'HTTP_X_FORWARDED_FOR' => '10.9.8.7',
        ];

        $this->assertFalse($loginManager->checkCredentials($server, $this->login, 'b4dp455wd'));
    }

    /**
     * Check user credentials - a successful login logs the resolved client IP
     * and still stores the raw client identifier for session protection
     */
    public function testCheckCredentialsLogsResolvedIpOnSuccess(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('info')->with(
            static::callback(function (string $line) {
                return str_contains($line, '- 10.9.8.7 - Login successful');
            })
        );

        $realBanManager = new BanManager(
            [$this->trustedProxy],
            2,
            3600,
            $this->banFile,
            $this->createMock(LoggerInterface::class)
        );
        $loginManager = new LoginManager(
            $this->configManager,
            $this->sessionManager,
            $this->cookieManager,
            $realBanManager,
            $logger
        );

        $server = [
            'REMOTE_ADDR' => $this->trustedProxy,
            'HTTP_X_FORWARDED_FOR' => '10.9.8.7',
        ];

        $this->assertTrue($loginManager->checkCredentials($server, $this->login, $this->password));
        $this->assertEquals(client_ip_id($server), $this->session['ip']);
    }

    /**
     * Check user credentials through LDAP - server unreachable
     */
    public function testCheckCredentialsFromUnreachableLdap()
    {
        $this->configManager->set('ldap.host', 'dummy');
        $this->assertFalse(
            $this->loginManager->checkCredentials($this->server, $this->login, $this->password)
        );
    }

    /**
     * Check user credentials through LDAP - wrong login and password supplied
     */
    public function testCheckCredentialsFromLdapWrongLoginAndPassword()
    {
        $this->configManager->set('ldap.host', 'dummy');
        $this->assertFalse(
            $this->loginManager->checkCredentialsFromLdap($this->login, $this->password, function () {
                return null;
            }, function () {
                return false;
            })
        );
    }

    /**
     * Check user credentials through LDAP - correct login and password supplied
     */
    public function testCheckCredentialsFromLdapGoodLoginAndPassword()
    {
        $this->configManager->set('ldap.host', 'dummy');
        $this->assertTrue(
            $this->loginManager->checkCredentialsFromLdap($this->login, $this->password, function () {
                return null;
            }, function () {
                return true;
            })
        );
    }
}
