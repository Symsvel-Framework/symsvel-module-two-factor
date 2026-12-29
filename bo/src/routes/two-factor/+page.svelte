<script lang="ts">
  import { getProjectBrand } from '../../../../branding';
  const brandName = getProjectBrand();
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { onMount } from 'svelte';
  import QRCode from 'qrcode';
  import Button from '../../../../components/Button.svelte';
  import { uiLanguage } from '../../../../api/locales';
  import { generatedTranslation } from '../../../../i18n/generated-translations';
  import {
    pendingBoSecondFactor,
    completeBoSecondFactor,
    type SecondFactorChallenge
  } from '../../../../api/session';

  const language = $derived($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));

  function tr(key: string, fallback: string): string {
    return generatedTranslation(language, 'bo.two-factor.' + key) ?? fallback;
  }

  let challenge = $state<SecondFactorChallenge | null>(null);
  let code = $state('');
  let error = $state('');
  let busy = $state(false);
  let recoveryCodes = $state<string[]>([]);
  let qrCode = $state('');
  let qrLoading = $state(false);
  let qrFailed = $state(false);

  onMount(() => {
    challenge = pendingBoSecondFactor();
    if (!challenge) {
      void goto(resolve('/login'), { replaceState: true });
      return;
    }
    if (challenge.enrollment_required) {
      if (challenge.provisioning_uri?.startsWith('otpauth://totp/')) {
        void generateQrCode(challenge.provisioning_uri);
      } else {
        qrFailed = true;
      }
    }
  });

  async function generateQrCode(uri: string): Promise<void> {
    qrLoading = true;
    try {
      // A local data URL: the TOTP secret is never sent to a remote QR service.
      qrCode = await QRCode.toDataURL(uri, { errorCorrectionLevel: 'M', margin: 2, width: 240 });
    } catch {
      qrFailed = true;
    } finally {
      qrLoading = false;
    }
  }

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (!challenge || busy) return;
    busy = true;
    error = '';
    try {
      recoveryCodes = await completeBoSecondFactor(code.trim());
      code = '';
      if (recoveryCodes.length === 0) {
        await goto(resolve('/dashboard'), { replaceState: true });
      }
    } catch {
      error = tr('invalidCode', "Invalid or expired code. Check your authenticator app or sign in again.");
    } finally {
      busy = false;
    }
  }
</script>

<svelte:head><title>{tr('title', "Two-factor authentication")} | {$brandName} BO</title></svelte:head>

<main class="auth-shell">
  <section class="auth-card">
    <header><strong>{$brandName}</strong><span>BO</span></header>
    {#if recoveryCodes.length}
      <h1>{tr('recoveryTitle', "Recovery codes")}</h1>
      <p>{tr('recoveryHint', "Keep these codes safe. They will not be shown again.")}</p>
      <ul>
        {#each recoveryCodes as recovery (recovery)}
          <li><code>{recovery}</code></li>
        {/each}
      </ul>
      <div class="recovery-actions bo-stack bo-u-mt-6">
        <Button variant="success" onclick={() => goto(resolve('/dashboard'), { replaceState: true })}>{tr('saved', "I saved my codes")}</Button>
      </div>
    {:else if challenge}
      <h1>{challenge.enrollment_required ? tr('enroll', "Enable two-factor authentication") : tr('title', "Two-factor authentication")}</h1>
      {#if challenge.enrollment_required}
        <p>{tr('qrInstruction', "Scan this QR code with your TOTP authenticator app.")}</p>
        {#if qrCode}
          <div class="totp-qr">
            <img src={qrCode} alt={tr('qrAlt', "Two-factor authentication setup QR code")} width="240" height="240" />
          </div>
        {:else if qrLoading}
          <p role="status">{tr('qrLoading', "Generating QR code…")}</p>
        {:else if qrFailed}
          <p role="status">{tr('qrFailed', "QR code unavailable. Use the manual setup below.")}</p>
        {/if}
        {#if challenge.totp_secret}
          <details open={qrFailed}>
            <summary>{tr('manual', "Manual setup")}</summary>
            <p>{tr('manualHint', "If you cannot scan the QR code, add this key to your app:")}</p>
            <code class="totp-secret">{challenge.totp_secret}</code>
          </details>
        {/if}
        <p>{tr('firstCode', "Once the account is added, enter its first six-digit code.")}</p>
      {:else}
        <p>{tr('challengeHint', "Enter a six-digit TOTP code or a recovery code.")}</p>
      {/if}
      {#if error}<p class="alert" role="alert">{error}</p>{/if}
      <form class="form" onsubmit={submit}>
        <label for="two-factor-code">{tr('codeLabel', "Verification code")}</label>
        <input id="two-factor-code" type="text" inputmode="text" autocomplete="one-time-code" bind:value={code} required />
        <button type="submit" disabled={busy}>{busy ? tr('busy', "Verifying…") : tr('submit', "Confirm")}</button>
      </form>
      <p><a href={resolve('/login')}>{tr('restart', "Start sign-in again")}</a></p>
    {/if}
  </section>
</main>

<style>
  .totp-qr {
    display: block;
    width: fit-content;
    max-width: 100%;
    margin: var(--bo-space-4) auto;
    padding: var(--bo-space-3);
    /* QR quiet zone must stay white regardless of BO theme. */
    background: #fff;
    border-radius: var(--bo-radius-surface);
  }

  .totp-qr img {
    display: block;
    max-width: 100%;
    height: auto;
  }

  .totp-secret {
    display: block;
    overflow-wrap: anywhere;
    margin: var(--bo-space-2) 0 var(--bo-space-4);
    padding: var(--bo-space-2-5) var(--bo-space-3);
    border: 1px solid var(--bo-border);
    border-radius: var(--bo-radius-control);
    background: var(--bo-surface-muted);
    color: var(--bo-text);
  }
  .auth-card li code {
    display: inline-block;
    overflow-wrap: anywhere;
    padding: var(--bo-space-1-5) var(--bo-space-2-5);
    margin: var(--bo-space-0-75) 0;
    border: 1px solid var(--bo-border);
    border-radius: var(--bo-radius-control);
    background: var(--bo-surface-muted);
    color: var(--bo-text);
  }
</style>
