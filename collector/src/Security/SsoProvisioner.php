<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Sas\Bundle\Sso\OidcException;

/**
 * Compte Lupa d'une personne connectée par Keycloak (ADR 0012) : retrouvé par son identifiant « sub », créé à la
 * première connexion, rôle recalculé à chaque connexion. Un compte local n'est jamais rattaché à Keycloak.
 */
final readonly class SsoProvisioner
{
    public function __construct(
        private UserRepository $users,
        private EntityManagerInterface $em,
    ) {
    }

    /** @throws OidcException */
    public function provision(string $subject, string $username, Role $role): User
    {
        $user = $this->users->findOneBy(['ssoSubject' => $subject]);
        $holder = $this->users->findOneBy(['username' => $username]);
        if (null !== $holder && $holder !== $user) {
            // Un compte local (ou un autre compte Keycloak) porte déjà ce nom : jamais de prise de contrôle
            throw new OidcException(\sprintf('Un autre compte Lupa porte déjà le nom « %s » : demandez à un administrateur de le renommer ou de le supprimer.', $username));
        }

        if (null === $user) {
            $user = User::fromSso($subject, $username, $role);
            $this->em->persist($user);
        } else {
            $user->renameFromSso($username);
            $user->setRole($role);
        }
        $this->em->flush();

        return $user;
    }
}
