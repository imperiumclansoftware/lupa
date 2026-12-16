# 0012 — Connexion avec Keycloak (OpenID Connect)

Statut : accepté — 2026-12-16

## Contexte

Les organisations qui exploitent Lupa gèrent souvent leurs comptes dans Keycloak : elles veulent que Rémus et
Romulus utilisent ces comptes (authentification unique, départs gérés à un seul endroit, double authentification
imposée par Keycloak) plutôt que des comptes locaux. Les droits de Lupa sont trois rôles hiérarchiques (ADR 0010).
Romulus est sur un réseau isolé : son Keycloak, s'il en a un, est lui aussi dans la zone isolée.

## Décision

- **Protocole** : OpenID Connect, flux *authorization code* avec PKCE S256, client **confidentiel** (secret). La
  configuration de l'émetteur vient de son document de découverte ; l'émetteur annoncé doit être exactement celui
  configuré. Le jeton d'identité est vérifié entièrement : signature RS256 avec la JWKS de l'émetteur, `iss`,
  `aud`, `azp`, `exp`, `iat`, `nonce`. Code commun aux deux applications : `shared/src/Sso`.
- **Configuration dans l'interface** (Réglages › Authentification, administrateurs) et non par variables
  d'environnement : émetteur, client, secret **chiffré en base** (`SecretSealer`, comme la clé S3), libellé du
  bouton, correspondance des rôles, bouton « Tester ». Les adresses à déclarer dans Keycloak y sont affichées.
- **Rôles** : lus dans les rôles du client (par défaut), les rôles du domaine ou les groupes. Noms par défaut
  `lupa-lecteur`, `lupa-operateur`, `lupa-admin`. Le plus fort l'emporte ; **sans rôle, connexion refusée**. Ils
  sont lus dans le jeton d'identité, sinon dans le jeton d'accès reçu du même échange et vérifié de la même façon
  (`azp` = ce client) : c'est là que Keycloak les place avec ses réglages par défaut, ce qui évite un mappeur.
- **Comptes** : créés à la première connexion, retrouvés ensuite par l'identifiant `sub` ; le **rôle est
  recalculé à chaque connexion** et ne se modifie pas dans Lupa. Un compte local du même nom n'est **jamais**
  rattaché à Keycloak (pas de prise de contrôle) : la connexion est refusée avec un message. Les comptes Keycloak
  n'ont pas de mot de passe dans Lupa : connexion par mot de passe, changement de mot de passe et double
  authentification leur sont refusés.
- **Cookie de session en SameSite=Strict** (inchangé) : il n'est pas envoyé au retour de Keycloak, navigation venue
  d'un autre site. State, nonce, vérificateur PKCE et page de retour voyagent donc dans un cookie dédié
  (`sas_oidc`), chiffré et authentifié, `SameSite=Lax`, `HttpOnly`, limité à `/api/auth/oidc`, valable 10 minutes
  et effacé dès le retour, quel qu'en soit le résultat. La session est ouverte (identifiant renouvelé) au retour.
- **Connexion locale** : conservée par défaut. L'administrateur peut la désactiver ; en cas de panne de Keycloak,
  `php bin/console app:sso:disable` sur le serveur la rétablit.
- **Déconnexion** : la session Lupa est fermée, puis le navigateur passe par la déconnexion de Keycloak
  (`end_session_endpoint`, `id_token_hint`), qui revient sur l'écran de connexion.

## Conséquences

- La double authentification des comptes Keycloak relève de Keycloak. Les guidelines la rendent **obligatoire
  pour les administrateurs** : le guide de l'interface demande de l'imposer dans Keycloak (action requise
  *Configure OTP*) ; Lupa ne peut pas le vérifier.
- Retirer un rôle dans Keycloak s'applique à la connexion suivante ; une session déjà ouverte reste valide jusqu'à
  la déconnexion, sauf si le compte est supprimé dans Lupa (Comptes).
- Romulus contacte Keycloak (découverte, clés, échange du code) : ce Keycloak doit être dans la zone isolée. Les
  politiques de sécurité et de confidentialité le mentionnent.
- Seul RS256 est accepté (algorithme par défaut des domaines Keycloak).
- Vérifié avec Keycloak 26.8 (rôles du client dans le jeton d'accès, *Full scope allowed* désactivé, PKCE S256,
  déconnexion), et par des tests sans réseau face à un Keycloak simulé.
