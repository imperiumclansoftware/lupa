import { HttpClient } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { firstValueFrom } from 'rxjs';
import { errorMessage } from './api';
import { Auth } from './auth';
import { CopyButton } from './copy-button';
import { Icon } from './icon';
import { Toasts } from './toast';

type RoleSource = 'client' | 'realm' | 'groups';
interface RoleNames {
  admin: string;
  operator: string;
  reader: string;
}

export interface SsoConfig {
  enabled: boolean;
  label: string;
  issuer: string;
  clientId: string;
  roleSource: RoleSource;
  roles: RoleNames;
  localLogin: boolean;
}

interface SsoState {
  config: (SsoConfig & { hasSecret: boolean }) | null;
  defaults: { roles: RoleNames };
  redirectUri: string;
  postLogoutUri: string;
  origin: string;
}

/**
 * Réglages › Authentification (administrateurs) : connexion avec Keycloak (OpenID Connect, ADR 0012), rôles
 * Keycloak correspondant aux rôles de Lupa, et guide de configuration du client Keycloak.
 */
@Component({
  selector: 'sas-sso-settings',
  imports: [FormsModule, Icon, CopyButton],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (error()) {
      <div class="alert alert-danger">{{ error() }}</div>
    }
    @if (state(); as s) {
      <section class="card card-body stack">
        <div class="row">
          <sas-icon name="key" />
          <h2>Connexion avec Keycloak</h2>
          <span class="badge" [class.badge-accent]="active()">{{
            active() ? 'Active' : 'Inactive'
          }}</span>
        </div>
        <p class="muted">
          Les personnes se connectent avec leur compte Keycloak (authentification unique). Leur
          compte
          {{ app() }} est créé à la première connexion, et son rôle est recalculé à chaque connexion
          à partir de leurs rôles Keycloak : le plus fort l’emporte, sans rôle la connexion est
          refusée. Mot de passe et double authentification se gèrent alors dans Keycloak.
        </p>
      </section>

      <section class="card card-body stack">
        <h2>À déclarer dans le client Keycloak</h2>
        <div class="kv">
          <span class="subtle">Valid redirect URIs</span>
          <span class="value"
            ><code>{{ s.redirectUri }}</code
            ><sas-copy [text]="s.redirectUri" label="Copier"
          /></span>
          <span class="subtle">Valid post logout redirect URIs</span>
          <span class="value"
            ><code>{{ s.postLogoutUri }}</code
            ><sas-copy [text]="s.postLogoutUri" label="Copier"
          /></span>
          <span class="subtle">Web origins</span>
          <span class="value"
            ><code>{{ s.origin }}</code
            ><sas-copy [text]="s.origin" label="Copier"
          /></span>
        </div>
        <p class="hint">
          Adresses calculées à partir de <code>PUBLIC_URL</code> (ou de l’adresse de cette page) :
          derrière un proxy HTTPS, renseignez <code>PUBLIC_URL</code> et
          <code>TRUSTED_PROXIES</code>.
        </p>
      </section>

      <form class="card card-body stack" (ngSubmit)="save()">
        <h2>Paramètres</h2>
        @if (formError()) {
          <div class="alert alert-danger">{{ formError() }}</div>
        }
        <label class="check"
          ><input type="checkbox" name="enabled" [(ngModel)]="form.enabled" /><span
            >Proposer la connexion avec Keycloak<br /><span class="subtle"
              >Bouton sur l’écran de connexion ; Keycloak est vérifié à l’enregistrement.</span
            ></span
          ></label
        >
        <div class="grid two">
          <div class="field">
            <label for="sso-issuer">Émetteur (issuer)</label>
            <input
              class="input mono"
              id="sso-issuer"
              name="issuer"
              required
              [(ngModel)]="form.issuer"
              (ngModelChange)="tested.set(null)"
              placeholder="https://keycloak.intranet/realms/lupa"
            />
          </div>
          <div class="field">
            <label for="sso-label">Texte du bouton</label>
            <input
              class="input"
              id="sso-label"
              name="label"
              [(ngModel)]="form.label"
              placeholder="Keycloak"
            />
          </div>
        </div>
        <div class="grid two">
          <div class="field">
            <label for="sso-client">Client ID</label>
            <input
              class="input mono"
              id="sso-client"
              name="clientId"
              required
              autocomplete="off"
              [(ngModel)]="form.clientId"
              [placeholder]="'lupa-' + appSlug()"
            />
          </div>
          <div class="field">
            <label for="sso-secret">Client secret</label>
            <input
              class="input mono"
              id="sso-secret"
              name="secret"
              type="password"
              autocomplete="new-password"
              [(ngModel)]="secret"
              [placeholder]="
                s.config?.hasSecret
                  ? 'Inchangé (enregistré, chiffré)'
                  : 'Onglet « Credentials » du client'
              "
            />
          </div>
        </div>

        <fieldset class="roles">
          <legend>Rôles Keycloak donnant accès à {{ app() }}</legend>
          <div class="field">
            <label for="sso-source">Où les lire</label>
            <select class="select" id="sso-source" name="roleSource" [(ngModel)]="form.roleSource">
              <option value="client">Rôles du client (recommandé)</option>
              <option value="realm">Rôles du domaine (realm)</option>
              <option value="groups">Groupes (mappeur « Group Membership » requis)</option>
            </select>
          </div>
          <div class="grid three">
            <div class="field">
              <label for="sso-admin">Administrateur</label>
              <input
                class="input mono"
                id="sso-admin"
                name="admin"
                required
                [(ngModel)]="form.roles.admin"
              />
            </div>
            <div class="field">
              <label for="sso-operator">Opérateur</label>
              <input
                class="input mono"
                id="sso-operator"
                name="operator"
                required
                [(ngModel)]="form.roles.operator"
              />
            </div>
            <div class="field">
              <label for="sso-reader">Lecteur</label>
              <input
                class="input mono"
                id="sso-reader"
                name="reader"
                required
                [(ngModel)]="form.roles.reader"
              />
            </div>
          </div>
        </fieldset>

        <label class="check"
          ><input type="checkbox" name="localLogin" [(ngModel)]="form.localLogin" /><span
            >Garder aussi la connexion par mot de passe (comptes locaux)<br /><span class="subtle"
              >Décochée, seuls les comptes Keycloak se connectent. En cas de panne de Keycloak :
              <code>{{ disableCommand() }}</code> sur le serveur la rétablit.</span
            ></span
          ></label
        >
        @if (!form.localLogin && !auth.user()?.sso) {
          <div class="alert alert-warn">
            Vous êtes connecté avec un compte local : vérifiez d’abord qu’un compte Keycloak
            administrateur fonctionne, sinon vous ne pourrez plus vous reconnecter.
          </div>
        }
        @if (tested(); as t) {
          <div class="alert" [class.alert-ok]="t.ok" [class.alert-danger]="!t.ok">
            {{ t.message }}
          </div>
        }
        <div class="row buttons">
          <button type="button" class="btn btn-ghost" (click)="test()" [disabled]="testing()">
            <sas-icon name="refresh" />{{ testing() ? 'Test…' : 'Tester' }}
          </button>
          <button type="submit" class="btn btn-primary" [disabled]="busy()">Enregistrer</button>
        </div>
      </form>

      <section class="card card-body stack guide">
        <div class="row">
          <sas-icon name="help" />
          <h2>Configurer Keycloak</h2>
        </div>
        <ol>
          <li>
            <strong>Domaine (realm)</strong> : utilisez un domaine existant ou créez-en un (ex.
            <code>lupa</code>). L’émetteur est
            <code>https://&lt;keycloak&gt;/realms/&lt;domaine&gt;</code>.
            @if (appSlug() === 'romulus') {
              Romulus est sur le réseau isolé : son Keycloak doit être joignable depuis le serveur
              Romulus et depuis les postes, sans passer par Internet.
            }
          </li>
          <li>
            <strong>Client</strong> : <em>Clients › Create client</em>, type
            <em>OpenID Connect</em>, Client ID <code>lupa-{{ appSlug() }}</code
            >. Activez <em>Client authentication</em> (client confidentiel), gardez seulement
            <em>Standard flow</em> (désactivez <em>Direct access grants</em>). Renseignez les trois
            adresses ci-dessus. Dans <em>Advanced</em>, réglez
            <em>Proof Key for Code Exchange Code Challenge Method</em> sur <code>S256</code>. Copiez
            le secret depuis l’onglet <em>Credentials</em>. Enfin, dans
            <em>Client scopes › lupa-{{ appSlug() }}-dedicated › Scope</em>, désactivez
            <em>Full scope allowed</em> : le jeton ne porte plus que les rôles de ce client.
          </li>
          <li>
            <strong>Rôles</strong> : dans le client, onglet <em>Roles › Create role</em>, créez
            <code>{{ form.roles.reader }}</code> (consulter listes, paquets, alertes),
            <code>{{ form.roles.operator }}</code> (en plus : listes, mises à jour, exports et
            imports) et <code>{{ form.roles.admin }}</code> (en plus : comptes, réglages, liste
            noire, clés).
          </li>
          <li>
            <strong>Attribution</strong> : de préférence par groupes (<em>Groups › Create group</em
            >, par ex. « Lupa administrateurs », onglet
            <em>Role mapping › Assign role › Filter by clients</em>, puis <em>Members</em>), ou
            personne par personne (<em>Users › Role mapping</em>). Une personne sans aucun de ces
            rôles ne peut pas se connecter.
          </li>
          <li>
            <strong>Double authentification</strong> : obligatoire pour les administrateurs. Dans
            Keycloak, ajoutez l’action requise <em>Configure OTP</em> aux membres du groupe
            administrateurs, ou imposez l’OTP à tout le domaine (<em
              >Authentication › Required actions</em
            >
            et politique OTP).
          </li>
          <li>
            <strong>Rôles du domaine ou groupes</strong> : avec « Rôles du domaine », créez les
            trois rôles dans <em>Realm roles</em>. Avec « Groupes », ajoutez au client un mappeur
            <em>Group Membership</em> (nom de revendication <code>groups</code>), les groupes
            portant alors les noms ci-dessus.
          </li>
          <li>
            <strong>Retirer un accès</strong> : enlevez le rôle dans Keycloak ; il s’applique à la
            prochaine connexion. Pour couper une session ouverte tout de suite, supprimez aussi le
            compte dans <em>Comptes</em>.
          </li>
        </ol>
        <p class="hint">
          Un compte local portant déjà le même identifiant n’est jamais rattaché à Keycloak :
          renommez-le ou supprimez-le d’abord. Testez la connexion dans une fenêtre privée avant de
          désactiver les comptes locaux.
        </p>
      </section>
    }
  `,
  styles: `
    :host {
      display: grid;
      gap: 16px;
    }
    .kv {
      display: grid;
      grid-template-columns: auto 1fr;
      gap: 8px 16px;
      align-items: center;
    }
    .value {
      display: flex;
      align-items: center;
      gap: 8px;
      min-width: 0;
    }
    .value code {
      overflow-wrap: anywhere;
    }
    .two {
      grid-template-columns: 1fr 1fr;
    }
    .three {
      grid-template-columns: repeat(3, 1fr);
    }
    .roles {
      display: grid;
      gap: 12px;
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 12px 14px 14px;
    }
    .roles legend {
      padding: 0 6px;
      font-weight: 600;
    }
    .buttons {
      flex-wrap: wrap;
      gap: 12px;
      justify-content: flex-end;
    }
    .guide ol {
      display: grid;
      gap: 10px;
      margin: 0;
      padding-left: 20px;
    }
    .guide code {
      overflow-wrap: anywhere;
    }
    @media (max-width: 700px) {
      .two,
      .three,
      .kv {
        grid-template-columns: 1fr;
      }
    }
  `,
})
export class SsoSettings {
  /** Nom de l'application (Rémus, Romulus) */
  readonly app = input.required<string>();
  /** Commande de secours affichée (selon l'installation : make console…, docker exec…) */
  readonly disableCommand = input('php bin/console app:sso:disable');
  protected readonly auth = inject(Auth);
  private readonly http = inject(HttpClient);
  private readonly toasts = inject(Toasts);
  protected readonly state = signal<SsoState | null>(null);
  protected readonly error = signal('');
  protected readonly formError = signal('');
  protected readonly busy = signal(false);
  protected readonly testing = signal(false);
  protected readonly tested = signal<{ ok: boolean; message: string } | null>(null);
  protected form: SsoConfig = {
    enabled: false,
    label: 'Keycloak',
    issuer: '',
    clientId: '',
    roleSource: 'client',
    roles: { admin: 'lupa-admin', operator: 'lupa-operateur', reader: 'lupa-lecteur' },
    localLogin: true,
  };
  protected secret = '';

  constructor() {
    void this.refresh();
  }

  /** Bouton Keycloak proposé sur l'écran de connexion (activée et secret enregistré) */
  protected active(): boolean {
    const config = this.state()?.config;
    return !!config && config.enabled && config.hasSecret;
  }

  protected appSlug(): string {
    return this.app().normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  }

  protected async save(): Promise<void> {
    this.busy.set(true);
    try {
      const state = await firstValueFrom(this.http.put<SsoState>('/api/sso', this.payload()));
      this.secret = '';
      this.formError.set('');
      this.apply(state);
      await this.auth.load(true);
      this.toasts.ok('Réglages Keycloak enregistrés.');
    } catch (e) {
      this.formError.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected async test(): Promise<void> {
    this.testing.set(true);
    try {
      this.tested.set(
        await firstValueFrom(
          this.http.post<{ ok: boolean; message: string }>('/api/sso/test', this.payload()),
        ),
      );
    } catch (e) {
      this.tested.set({ ok: false, message: errorMessage(e) });
    } finally {
      this.testing.set(false);
    }
  }

  private payload(): SsoConfig & { secret: string | null } {
    return { ...this.form, roles: { ...this.form.roles }, secret: this.secret || null };
  }

  private async refresh(): Promise<void> {
    try {
      this.apply(await firstValueFrom(this.http.get<SsoState>('/api/sso')));
      this.error.set('');
    } catch (e) {
      this.error.set(errorMessage(e));
    }
  }

  private apply(state: SsoState): void {
    if (state.config) {
      const { enabled, label, issuer, clientId, roleSource, roles, localLogin } = state.config;
      this.form = { enabled, label, issuer, clientId, roleSource, roles: { ...roles }, localLogin };
    } else {
      this.form = { ...this.form, roles: { ...state.defaults.roles } };
    }
    this.state.set(state);
  }
}
