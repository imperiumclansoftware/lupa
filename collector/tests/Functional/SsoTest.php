<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Security\Role;
use App\Tests\Support\Csrf;
use App\Tests\Support\FakeKeycloak;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Sas\Bundle\Sso\OidcClient;
use Sas\Bundle\Sso\OidcFlow;
use Sas\Bundle\Sso\SsoSettings;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Connexion avec Keycloak (ADR 0012), de bout en bout face à un Keycloak simulé : réglages par un administrateur,
 * aller-retour, compte créé avec le rôle Keycloak, garde-fous (nom déjà pris, aucun rôle, mot de passe, rôle).
 */
final class SsoTest extends WebTestCase
{
    private KernelBrowser $client;
    private FakeKeycloak $keycloak;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->keycloak = new FakeKeycloak();
        static::getContainer()->set(OidcClient::class, new OidcClient($this->keycloak->http()));
        static::getContainer()->get('cache.rate_limiter')->clear();

        $em = $this->em();
        $em->getConnection()->executeStatement('PRAGMA foreign_keys = OFF');
        $tool = new SchemaTool($em);
        $tool->dropDatabase();
        $tool->createSchema($em->getMetadataFactory()->getAllMetadata());
        $em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $this->localUser('admin', Role::Admin);
    }

    public function testSettingsAreAdminOnlyAndSecretIsNeverReturned(): void
    {
        $this->loginAs('lecteur', Role::Reader);
        $this->client->request('GET', '/api/sso');
        self::assertResponseStatusCodeSame(403);

        $this->configure();
        self::assertResponseIsSuccessful();
        $view = $this->json();
        self::assertTrue($view['config']['enabled']);
        self::assertTrue($view['config']['hasSecret']);
        self::assertArrayNotHasKey('secret', $view['config']);
        self::assertStringNotContainsString('s3cr3t', (string) $this->client->getResponse()->getContent());
        self::assertSame('http://localhost/api/auth/oidc/callback', $view['redirectUri']);
        // Secret chiffré en base
        $stored = (string) $this->em()->getConnection()->fetchOne('SELECT value FROM setting WHERE name = ?', [SsoSettings::KEY]);
        self::assertStringNotContainsString('s3cr3t', $stored);

        $this->client->jsonRequest('POST', '/api/sso/test', ['issuer' => FakeKeycloak::ISSUER, 'clientId' => FakeKeycloak::CLIENT, 'roles' => SsoSettings::DEFAULT_ROLES]);
        self::assertTrue($this->json()['ok'], (string) $this->client->getResponse()->getContent());
    }

    public function testFullLoginCreatesAccountWithKeycloakRole(): void
    {
        $this->configure();
        $this->logout();

        $this->client->request('GET', '/api/session');
        self::assertSame(['enabled' => true, 'label' => 'Keycloak de test', 'localLogin' => true], $this->json()['sso']);

        $this->keycloakLogin(['lupa-operateur']);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertSame('http://localhost/listes', $location, 'retour à la page demandée');

        $this->client->request('GET', '/api/session');
        $user = $this->json()['user'];
        self::assertSame('alice', $user['username']);
        self::assertSame('operator', $user['role']);
        self::assertTrue($user['sso']);

        // Deuxième connexion : le rôle suit Keycloak
        $this->logout();
        $this->keycloakLogin(['lupa-lecteur']);
        $this->client->request('GET', '/api/session');
        self::assertSame('reader', $this->json()['user']['role']);
        self::assertSame(1, $this->em()->getRepository(User::class)->count(['username' => 'alice']));

        // Mot de passe et double authentification gérés par Keycloak
        $this->client->jsonRequest('POST', '/api/account/password', ['current' => 'x', 'password' => 'un mot de passe solide 42']);
        self::assertResponseStatusCodeSame(409);

        // Déconnexion : adresse de fin de session Keycloak
        $this->client->jsonRequest('POST', '/api/logout');
        self::assertStringStartsWith(FakeKeycloak::ISSUER.'/protocol/openid-connect/logout?', (string) $this->json()['logoutUrl']);
    }

    public function testKeycloakAccountCannotUsePasswordLoginAndAdminCannotChangeItsRole(): void
    {
        $this->configure();
        $this->logout();
        $this->keycloakLogin(['lupa-lecteur']);
        $this->logout();

        $this->client->jsonRequest('POST', '/api/login', ['username' => 'alice', 'password' => '']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Identifiant ou mot de passe incorrect.', $this->json()['error']);

        $this->loginAs('chef', Role::Admin);
        $alice = $this->em()->getRepository(User::class)->findOneBy(['username' => 'alice']);
        self::assertNotNull($alice);
        $this->client->jsonRequest('PUT', '/api/users/'.$alice->getId()->toRfc4122(), ['role' => 'admin']);
        self::assertResponseStatusCodeSame(409);
    }

    public function testRefusals(): void
    {
        $this->configure();
        $this->logout();

        // Aucun rôle Lupa
        $this->keycloakLogin(['autre-application']);
        self::assertStringContainsString('/connexion?erreur=', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertStringContainsString('aucun', urldecode((string) $this->client->getResponse()->headers->get('Location')));
        $this->client->request('GET', '/api/session');
        self::assertNull($this->json()['user']);

        // Un compte local porte déjà ce nom : pas de prise de contrôle
        $this->keycloakLogin(['lupa-admin'], 'admin');
        self::assertStringContainsString('porte déjà le nom', urldecode((string) $this->client->getResponse()->headers->get('Location')));
        self::assertFalse($this->em()->getRepository(User::class)->findOneBy(['username' => 'admin'])?->isSso());

        // Retour sans le cookie du flux (autre navigateur, ou rejoué)
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/auth/oidc/callback?state=x&code=y');
        self::assertStringContainsString('expir', urldecode((string) $this->client->getResponse()->headers->get('Location')));
    }

    public function testLocalLoginCanBeDisabled(): void
    {
        $this->configure(['localLogin' => false]);
        $this->logout();
        $this->client->jsonRequest('POST', '/api/login', ['username' => 'admin', 'password' => 'mot de passe admin 123']);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('désactivée', $this->json()['error']);

        static::getContainer()->get(SsoSettings::class)->disable();
        $this->client->jsonRequest('POST', '/api/login', ['username' => 'admin', 'password' => 'mot de passe admin 123']);
        self::assertResponseIsSuccessful();
    }

    /** @param array<string, mixed> $extra */
    private function configure(array $extra = []): void
    {
        $this->loginAs('chef-'.bin2hex(random_bytes(2)), Role::Admin);
        $this->client->jsonRequest('PUT', '/api/sso', $extra + [
            'enabled' => true,
            'label' => 'Keycloak de test',
            'issuer' => FakeKeycloak::ISSUER,
            'clientId' => FakeKeycloak::CLIENT,
            'secret' => 's3cr3t',
            'roleSource' => 'client',
            'roles' => SsoSettings::DEFAULT_ROLES,
            'localLogin' => true,
        ]);
    }

    /** @param list<string> $roles */
    private function keycloakLogin(array $roles, string $username = 'alice'): void
    {
        $this->client->request('GET', '/api/auth/oidc?retour=/listes');
        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertNotNull($this->client->getCookieJar()->get(OidcFlow::COOKIE, '/api/auth/oidc'));

        $this->keycloak->nonce = \is_string($query['nonce'] ?? null) ? $query['nonce'] : null;
        $this->keycloak->idClaims = FakeKeycloak::claims('sub-'.$username, $username);
        $this->keycloak->accessClaims = FakeKeycloak::claims('sub-'.$username, $username, ['aud' => 'account', 'resource_access' => [FakeKeycloak::CLIENT => ['roles' => $roles]]]);
        $this->client->request('GET', '/api/auth/oidc/callback?'.http_build_query(['state' => $query['state'] ?? '', 'code' => 'code-'.$username]));
        self::assertResponseRedirects();
        self::assertNull($this->client->getCookieJar()->get(OidcFlow::COOKIE, '/api/auth/oidc'), 'cookie du flux à usage unique');
    }

    private function loginAs(string $username, Role $role): void
    {
        $this->client->loginUser($this->localUser($username, $role));
        Csrf::prime($this->client);
    }

    private function localUser(string $username, Role $role): User
    {
        $user = new User($username, $role);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'mot de passe admin 123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function logout(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/session');
        Csrf::prime($this->client);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
