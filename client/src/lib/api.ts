import { API_BASE_URL } from './utils';

export const AUTH_TOKEN_KEY = 'sapphire_token';

/**
 * Get stored auth token
 */
export function getAuthToken(): string | null {
  if (typeof window === 'undefined') return null;
  return localStorage.getItem(AUTH_TOKEN_KEY);
}

/**
 * Store auth token
 */
export function setAuthToken(token: string): void {
  if (typeof window !== 'undefined') {
    localStorage.setItem(AUTH_TOKEN_KEY, token);
  }
}

/**
 * Remove auth token
 */
export function removeAuthToken(): void {
  if (typeof window !== 'undefined') {
    localStorage.removeItem(AUTH_TOKEN_KEY);
  }
}

/**
 * True if the JWT is missing, malformed, or past its `exp` time (30s leeway).
 */
export function isTokenExpired(token: string | null): boolean {
  if (!token) return true;
  try {
    const part = token.split('.')[1];
    if (!part) return true;
    const json = JSON.parse(atob(part.replace(/-/g, '+').replace(/_/g, '/')));
    if (typeof json.exp !== 'number') return false;
    return json.exp * 1000 < Date.now() + 30_000;
  } catch {
    return true;
  }
}

/**
 * Clear the stored session and send the user to sign in again, returning them to the current page.
 */
export function expireSessionAndRedirect(): void {
  if (typeof window === 'undefined') return;
  removeAuthToken();
  localStorage.removeItem('adminUser');
  localStorage.removeItem('sapphire-user');
  const here = window.location.pathname + window.location.search;
  if (!window.location.pathname.startsWith('/auth')) {
    window.location.href = '/auth?expired=1&redirect=' + encodeURIComponent(here);
  }
}

/**
 * Authenticated fetch helper that automatically attaches Bearer token header
 */
export async function authFetch(input: string, init?: RequestInit): Promise<Response> {
  const token = getAuthToken();
  const headers = new Headers(init?.headers || {});

  if (token && !headers.has('Authorization')) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  // If URL is relative, prepend API_BASE_URL
  const url = input.startsWith('http') ? input : `${API_BASE_URL}${input.startsWith('/') ? input : `/${input}`}`;

  const response = await fetch(url, {
    ...init,
    headers,
  });

  // Handle unauthorized/expired token: a signed-in user whose token was rejected must sign in again,
  // otherwise pages show "empty" data while still looking logged in.
  if (response.status === 401 && typeof window !== 'undefined' && token) {
    expireSessionAndRedirect();
  }

  return response;
}
