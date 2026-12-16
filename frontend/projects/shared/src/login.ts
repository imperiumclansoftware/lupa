import { ChangeDetectionStrategy, Component, inject, input, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { errorMessage } from './api';
import { Auth } from './auth';
import { Logo, LogoName } from './logo';

@Component({
  selector: 'sas-login-page',
  imports: [FormsModule, Logo],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <main class="login">
      <sas-logo class="watermark" [name]="logo()" [size]="520" [bare]="true" aria-hidden="true" />
      <div class="column">
        <header class="brand">
          <sas-logo [name]="logo()" [size]="64" />
          <h1 class="wordmark">{{ brand() }}</h1>
          <p>{{ product() }}</p>
        </header>

        @if (auth.twoFactorPending()) {
          <form class="card card-body" (ngSubmit)="verify()">
            <h2>Double authentification</h2>
            @if (error()) {
              <div class="alert alert-danger" role="alert">{{ error() }}</div>
            }
            <div class="field">
              <label for="code">Code de l’application d’authentification</label>
              <input
                class="input code"
                id="code"
                name="code"
                inputmode="text"
                autocomplete="one-time-code"
                required
                [(ngModel)]="code"
                autofocus
              />
              <small class="subtle"
                >Six chiffres, ou l’un de vos codes de secours (XXXXX-XXXXX).</small
              >
            </div>
            <button class="btn btn-primary" type="submit" [disabled]="busy()">
              {{ busy() ? 'Vérification…' : 'Valider' }}
            </button>
            <button class="btn btn-ghost" type="button" (click)="cancel()">
              Changer de compte
            </button>
          </form>
        } @else {
          <form class="card card-body" (ngSubmit)="submit()">
            <h2>Connexion</h2>
            @if (error()) {
              <div class="alert alert-danger" role="alert">{{ error() }}</div>
            }
            @if (auth.sso().enabled) {
              <!-- Navigation complète vers Keycloak, retour par /api/auth/oidc/callback (ADR 0012) -->
              <a class="btn btn-primary sso" [href]="ssoHref()"
                >Se connecter avec {{ auth.sso().label }}</a
              >
              @if (auth.sso().localLogin) {
                <p class="divider"><span>ou avec un compte local</span></p>
              }
            }
            @if (!auth.sso().enabled || auth.sso().localLogin) {
              <div class="field">
                <label for="username">Identifiant</label>
                <input
                  class="input"
                  id="username"
                  name="username"
                  autocomplete="username"
                  required
                  [(ngModel)]="username"
                  autofocus
                />
              </div>
              <div class="field">
                <label for="current-password">Mot de passe</label>
                <input
                  class="input"
                  id="current-password"
                  name="password"
                  type="password"
                  autocomplete="current-password"
                  required
                  [(ngModel)]="password"
                />
              </div>
              <button
                class="btn"
                [class.btn-primary]="!auth.sso().enabled"
                type="submit"
                [disabled]="busy()"
              >
                {{ busy() ? 'Connexion…' : 'Se connecter' }}
              </button>
              @if (!auth.sso().enabled) {
                <p class="subtle">
                  Pas encore de compte ? Créez-le sur le serveur : <code>{{ command() }}</code>
                </p>
              }
            }
          </form>
        }
        <footer class="family">
          <sas-logo name="lupa" [size]="16" [bare]="true" />Lupa · Rémus collecte, Romulus sert
        </footer>
      </div>
    </main>
  `,
  styles: `
    .login {
      position: relative;
      overflow: hidden;
      min-height: 100dvh;
      display: grid;
      place-items: center;
      padding: 24px;
      background:
        radial-gradient(700px 420px at 15% 10%, rgb(255 255 255 / 0.12), transparent 70%),
        linear-gradient(150deg, var(--sidebar-bg-2), var(--sidebar-bg) 60%);
    }
    .watermark {
      position: absolute;
      right: -90px;
      bottom: -110px;
      color: #fff;
      opacity: 0.07;
      pointer-events: none;
    }
    .column {
      position: relative;
      display: grid;
      gap: 26px;
      width: min(400px, 100%);
    }
    .brand {
      display: grid;
      justify-items: center;
      gap: 6px;
      text-align: center;
      color: #fff;
    }
    .brand sas-logo {
      --accent: rgb(255 255 255 / 0.16);
      --on-accent: #fff;
      margin-bottom: 8px;
      filter: drop-shadow(0 10px 24px rgb(0 0 0 / 0.3));
    }
    .brand h1 {
      font-size: 2.2rem;
    }
    .brand p {
      color: rgb(255 255 255 / 0.7);
    }
    form {
      display: grid;
      gap: 16px;
      padding: 28px;
      border-radius: 22px;
      box-shadow: 0 30px 60px -20px rgb(0 0 0 / 0.5);
    }
    form .btn {
      min-height: 42px;
    }
    .family {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      color: rgb(255 255 255 / 0.5);
      font-size: 0.8rem;
    }
    code {
      overflow-wrap: anywhere;
    }
    .sso {
      display: grid;
      place-items: center;
      text-decoration: none;
    }
    .divider {
      display: flex;
      align-items: center;
      gap: 10px;
      margin: 0;
      color: var(--text-3);
      font-size: 0.82rem;
    }
    .divider::before,
    .divider::after {
      content: '';
      flex: 1;
      border-top: 1px solid var(--border);
    }
    .input.code {
      font-family: var(--mono, monospace);
      font-size: 1.2rem;
      letter-spacing: 0.15em;
      text-align: center;
    }
  `,
})
export class LoginPage {
  readonly brand = input.required<string>();
  readonly product = input.required<string>();
  readonly logo = input.required<LogoName>();
  readonly command = input('make user');
  protected readonly auth = inject(Auth);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  protected username = '';
  protected password = '';
  protected code = '';
  protected readonly busy = signal(false);
  /** Erreur de connexion, dont celle renvoyée par le retour de Keycloak (?erreur=…) */
  protected readonly error = signal(this.route.snapshot.queryParamMap.get('erreur') ?? '');

  /** Départ vers Keycloak, avec la page à rouvrir au retour (chemin interne seulement, vérifié par le serveur) */
  protected ssoHref(): string {
    const back = this.route.snapshot.queryParamMap.get('retour');
    return '/api/auth/oidc' + (back ? '?retour=' + encodeURIComponent(back) : '');
  }

  protected async submit(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      if (await this.auth.login(this.username, this.password)) {
        this.password = '';
        return;
      }
      await this.enter();
    } catch (e) {
      this.error.set(errorMessage(e));
    } finally {
      this.busy.set(false);
    }
  }

  protected async verify(): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      await this.auth.verifyCode(this.code.trim());
      await this.enter();
    } catch (e) {
      this.error.set(errorMessage(e));
    } finally {
      this.code = '';
      this.busy.set(false);
    }
  }

  protected async cancel(): Promise<void> {
    this.error.set('');
    await this.auth.logout();
  }

  private async enter(): Promise<void> {
    await this.router.navigateByUrl(this.route.snapshot.queryParamMap.get('retour') ?? '/');
  }
}
