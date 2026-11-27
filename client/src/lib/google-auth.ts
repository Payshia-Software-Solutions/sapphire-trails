import { API_BASE_URL } from '@/lib/utils';

const GOOGLE_GSI_SRC = 'https://accounts.google.com/gsi/client';

let cachedGoogleClientId = '';

declare global {
  interface Window {
    google?: {
      accounts?: {
        oauth2?: {
          initTokenClient: (config: {
            client_id: string;
            scope: string;
            callback: (response: { access_token?: string; error?: string; error_description?: string }) => void;
            error_callback?: (err: { type?: string; message?: string }) => void;
          }) => {
            requestAccessToken: (overrideConfig?: { prompt?: string }) => void;
          };
        };
      };
    };
  }
}

export function getGoogleClientId(): string {
  return cachedGoogleClientId || process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID?.trim() || '';
}

export function isGoogleAuthConfigured(): boolean {
  return Boolean(getGoogleClientId());
}

/**
 * Resolve Google Client ID cleanly across Coolify/Docker build-time and runtime environments:
 * 1) Inlined Next.js NEXT_PUBLIC_GOOGLE_CLIENT_ID
 * 2) Live Next.js runtime /api/auth/google-config (for Coolify runtime-only env vars)
 * 3) PHP backend /auth/google/config/ reading server GOOGLE_CLIENT_ID
 */
export async function resolveGoogleClientId(): Promise<string> {
  const inlined = getGoogleClientId();
  if (inlined) {
    cachedGoogleClientId = inlined;
    return inlined;
  }

  try {
    const localRes = await fetch('/api/auth/google-config', { cache: 'no-store' });
    if (localRes.ok) {
      const json = await localRes.json().catch(() => null);
      const id = typeof json?.clientId === 'string' ? json.clientId.trim() : '';
      if (id) {
        cachedGoogleClientId = id;
        return id;
      }
    }
  } catch {
    // Fallback to API server
  }

  try {
    const apiRes = await fetch(`${API_BASE_URL}/auth/google/config/`, { cache: 'no-store' });
    if (apiRes.ok) {
      const json = await apiRes.json().catch(() => null);
      const id = typeof json?.clientId === 'string' ? json.clientId.trim() : '';
      if (id) {
        cachedGoogleClientId = id;
        return id;
      }
    }
  } catch {
    // Handled by caller error below
  }

  return '';
}

function loadGoogleGsiScript(): Promise<void> {
  if (typeof window === 'undefined') {
    return Promise.reject(new Error('Google Sign-In must run in the browser.'));
  }

  if (window.google?.accounts?.oauth2) {
    return Promise.resolve();
  }

  return new Promise((resolve, reject) => {
    const existing = document.querySelector<HTMLScriptElement>(`script[src="${GOOGLE_GSI_SRC}"]`);
    if (existing) {
      existing.addEventListener('load', () => resolve(), { once: true });
      existing.addEventListener('error', () => reject(new Error('Failed to load Google Sign-In script.')), {
        once: true,
      });
      return;
    }

    const script = document.createElement('script');
    script.src = GOOGLE_GSI_SRC;
    script.async = true;
    script.defer = true;
    script.onload = () => resolve();
    script.onerror = () => reject(new Error('Failed to load Google Sign-In script.'));
    document.head.appendChild(script);
  });
}

/**
 * Open Google OAuth2 popup via Google Identity Services (no Firebase required)
 * and resolve with the verified Google OAuth2 access token.
 */
export async function requestGoogleAccessToken(): Promise<string> {
  const clientId = await resolveGoogleClientId();
  if (!clientId) {
    throw new Error(
      'Google Sign-In is not configured yet. Please ensure NEXT_PUBLIC_GOOGLE_CLIENT_ID is set (and enabled as a Build Variable in Coolify) or GOOGLE_CLIENT_ID is set on the server.'
    );
  }

  await loadGoogleGsiScript();

  const oauth2 = window.google?.accounts?.oauth2;
  if (!oauth2) {
    throw new Error('Google Identity Services could not be initialized.');
  }

  return new Promise((resolve, reject) => {
    const tokenClient = oauth2.initTokenClient({
      client_id: clientId,
      scope: 'openid email profile',
      callback: (response) => {
        if (response.error) {
          if (response.error === 'access_denied') {
            reject(new Error('POPUP_CANCELLED'));
            return;
          }
          reject(new Error(response.error_description || response.error));
          return;
        }
        if (!response.access_token) {
          reject(new Error('No access token returned from Google.'));
          return;
        }
        resolve(response.access_token);
      },
      error_callback: (err) => {
        if (err?.type === 'popup_closed') {
          reject(new Error('POPUP_CANCELLED'));
          return;
        }
        reject(new Error(err?.message || 'Google sign-in popup could not be opened.'));
      },
    });

    tokenClient.requestAccessToken({ prompt: 'select_account' });
  });
}
