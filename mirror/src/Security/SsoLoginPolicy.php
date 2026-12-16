<?php

namespace App\Security;

use App\Controller\SsoController;
use App\Entity\User;
use Sas\Bundle\Sso\OidcClient;
use Sas\Bundle\Sso\SsoSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Règles de connexion avec Keycloak actif (ADR 0012) : connexion par mot de passe refusée aux comptes Keycloak,
 * et à tous si l'administrateur l'a désactivée ; à la déconnexion, adresse de fin de session Keycloak.
 */
final readonly class SsoLoginPolicy
{
    public function __construct(
        private SsoSettings $settings,
        private OidcClient $oidc,
        #[Autowire('%env(default::PUBLIC_URL)%')]
        private ?string $publicUrl = null,
    ) {
    }

    /** Avant la vérification du mot de passe (connexion par identifiant et mot de passe uniquement) */
    #[AsEventListener(priority: 512)]
    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return;
        }
        if (!$this->settings->localLoginAllowed()) {
            throw new CustomUserMessageAuthenticationException('Connexion par mot de passe désactivée : utilisez la connexion avec Keycloak.');
        }
        $user = $passport->getUser();
        if ($user instanceof User && $user->isSso()) {
            // Même réponse qu'un mot de passe faux : le compte existe, mais il n'a pas de mot de passe dans Lupa
            throw new BadCredentialsException();
        }
    }

    /** Avant la fermeture de la session : la réponse donne au front l'adresse de déconnexion de Keycloak */
    #[AsEventListener(priority: 128)]
    public function onLogout(LogoutEvent $event): void
    {
        $request = $event->getRequest();
        $idToken = $request->hasSession() ? $request->getSession()->get(SsoController::ID_TOKEN) : null;
        $config = $this->settings->config();
        $url = null;
        if (\is_string($idToken) && null !== $config) {
            $base = rtrim($this->publicUrl ?: $request->getSchemeAndHttpHost(), '/');
            $url = $this->oidc->logoutUrl($config['issuer'], $config['clientId'], $idToken, $base.'/connexion');
        }
        $event->setResponse(new JsonResponse(['logoutUrl' => $url]));
    }
}
