<?php

namespace App\Controller;

use App\Security\AuditSubscriber;
use App\Security\Role;
use App\Security\SsoProvisioner;
use Psr\Log\LoggerInterface;
use Sas\Bundle\SecretSealer;
use Sas\Bundle\Sso\OidcClient;
use Sas\Bundle\Sso\OidcException;
use Sas\Bundle\Sso\OidcFlow;
use Sas\Bundle\Sso\SsoSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Connexion avec Keycloak (ADR 0012) : navigation complète du navigateur vers Keycloak, puis retour avec le code.
 * Les erreurs reviennent sur l'écran de connexion. Réglages › Authentification : administrateurs seulement.
 */
final class SsoController
{
    /** Jeton d'identité gardé en session pour la déconnexion côté Keycloak */
    public const string ID_TOKEN = 'sso_id_token';
    private const string CALLBACK = '/api/auth/oidc/callback';

    public function __construct(
        private readonly SsoSettings $settings,
        private readonly OidcClient $oidc,
        private readonly SecretSealer $sealer,
        #[Target('audit')]
        private readonly LoggerInterface $audit,
        #[Autowire('%env(default::PUBLIC_URL)%')]
        private readonly ?string $publicUrl = null,
    ) {
    }

    #[Route('/api/auth/oidc', methods: ['GET'])]
    public function start(Request $request): Response
    {
        $config = $this->settings->config();
        if (!$this->settings->enabled() || null === $config) {
            return $this->failure($request, 'La connexion avec Keycloak n\'est pas activée.');
        }
        $flow = OidcFlow::start($request->query->getString('retour') ?: null);
        try {
            $url = $this->oidc->authorizationUrl($config['issuer'], $config['clientId'], $this->base($request).self::CALLBACK, $flow);
        } catch (OidcException $e) {
            return $this->failure($request, $e->getMessage());
        }
        $response = new RedirectResponse($url);
        // SameSite=Lax : renvoyé au retour de Keycloak (navigation de premier niveau), contrairement à la session
        $response->headers->setCookie(Cookie::create(OidcFlow::COOKIE, $flow->seal($this->sealer), time() + OidcFlow::TTL, '/api/auth/oidc', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));

        return $response;
    }

    #[Route('/api/auth/oidc/callback', methods: ['GET'])]
    public function callback(Request $request, SsoProvisioner $accounts, Security $security): Response
    {
        $config = $this->settings->config();
        $cookie = $request->cookies->get(OidcFlow::COOKIE);
        try {
            if (!$this->settings->enabled() || null === $config) {
                throw new OidcException('La connexion avec Keycloak n\'est pas activée.');
            }
            if ('' !== $request->query->getString('error')) {
                throw new OidcException('access_denied' === $request->query->getString('error') ? 'Connexion annulée dans Keycloak.' : 'Keycloak a refusé la connexion.');
            }
            $flow = OidcFlow::resume($this->sealer, \is_string($cookie) ? $cookie : null, $request->query->getString('state'));
            $code = $request->query->getString('code');
            if ('' === $code) {
                throw new OidcException('Keycloak n\'a pas renvoyé de code de connexion.');
            }
            $identity = $this->oidc->complete($config['issuer'], $config['clientId'], $this->settings->secret(), $config['roleSource'], $code, $this->base($request).self::CALLBACK, $flow);
            $role = OidcClient::lupaRole($identity['roles'], $config['roles']);
            if (null === $role) {
                $this->audit->warning('Connexion Keycloak refusée : aucun rôle Lupa', AuditSubscriber::context($request, $identity['username']) + ['roles' => $identity['roles']]);

                throw new OidcException('Votre compte Keycloak n\'a aucun rôle pour Lupa : demandez à un administrateur de vous attribuer « '.implode(' », « ', $config['roles']).' ».');
            }
            $user = $accounts->provision($identity['subject'], $identity['username'], Role::from($role));
        } catch (OidcException $e) {
            $this->audit->warning('Connexion Keycloak refusée', AuditSubscriber::context($request) + ['reason' => $e->getMessage()]);

            return $this->forget($this->failure($request, $e->getMessage()), $request);
        }

        $security->login($user, 'json_login', 'main');
        $request->getSession()->set(self::ID_TOKEN, $identity['idToken']);
        $this->audit->info('Connexion par Keycloak', AuditSubscriber::context($request, $user->getUsername()) + ['role' => $role]);

        return $this->forget(new RedirectResponse($this->base($request).($flow->return ?? '/')), $request);
    }

    /** Réglages › Authentification : configuration (sans le secret) et adresses à déclarer dans Keycloak */
    #[Route('/api/sso', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse($this->view($request));
    }

    #[Route('/api/sso', methods: ['PUT'])]
    #[IsGranted('ROLE_ADMIN')]
    public function save(Request $request): JsonResponse
    {
        $input = SsoSettings::validate($request->toArray());
        if (\is_string($input)) {
            return new JsonResponse(['error' => $input], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [$config, $secret] = $input;
        if (null === $secret && !($this->settings->config()['hasSecret'] ?? false)) {
            return new JsonResponse(['error' => 'Saisissez le secret du client (onglet « Credentials » du client dans Keycloak).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($config['enabled']) {
            try {
                $this->oidc->discover($config['issuer']);
            } catch (OidcException $e) {
                return new JsonResponse(['error' => 'Keycloak n\'est pas activé : '.$e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        $this->settings->save($config, $secret);
        $this->audit->notice('Réglages Keycloak modifiés', AuditSubscriber::context($request) + ['enabled' => $config['enabled'], 'localLogin' => $config['localLogin'], 'issuer' => $config['issuer']]);

        return new JsonResponse($this->view($request));
    }

    #[Route('/api/sso/test', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function test(Request $request): JsonResponse
    {
        $input = SsoSettings::validate($request->toArray());
        if (\is_string($input)) {
            return new JsonResponse(['ok' => false, 'message' => $input]);
        }
        try {
            return new JsonResponse(['ok' => true, 'message' => $this->oidc->probe($input[0]['issuer'])]);
        } catch (OidcException $e) {
            return new JsonResponse(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function view(Request $request): array
    {
        $base = $this->base($request);

        return [
            'config' => $this->settings->config(),
            'defaults' => ['roles' => SsoSettings::DEFAULT_ROLES],
            // À déclarer dans le client Keycloak : « Valid redirect URIs » et « Valid post logout redirect URIs »
            'redirectUri' => $base.self::CALLBACK,
            'postLogoutUri' => $base.'/connexion',
            'origin' => $base,
        ];
    }

    private function failure(Request $request, string $message): RedirectResponse
    {
        return new RedirectResponse($this->base($request).'/connexion?'.http_build_query(['erreur' => $message], '', '&', \PHP_QUERY_RFC3986));
    }

    /** Le cookie du flux ne sert qu'une fois, quel que soit le résultat */
    private function forget(Response $response, Request $request): Response
    {
        $response->headers->clearCookie(OidcFlow::COOKIE, '/api/auth/oidc', null, $request->isSecure(), true, Cookie::SAMESITE_LAX);

        return $response;
    }

    /** Adresse publique (PUBLIC_URL derrière un proxy), sinon celle de la requête */
    private function base(Request $request): string
    {
        return rtrim($this->publicUrl ?: $request->getSchemeAndHttpHost(), '/');
    }
}
