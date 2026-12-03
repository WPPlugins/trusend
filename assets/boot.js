/*
 * TruSend chat on a WordPress site — the twin of shopify-app's
 * trusend-chat.liquid. `window.trusendChat` comes from trusend.php.
 *
 * No `data-app-id` on the widget script: the widget would boot anonymously on
 * its own before a signed-in user's token arrives. We load it and call init.
 */
(async () => {
  const { appId, page, widgetUrl, apiUrl, cookiePath, tokenUrl, nonce } =
    window.trusendChat;

  // Signed out of WordPress (trusend.php marks it on wp_logout): end the chat
  // session this browser holds BEFORE the widget can resume it, or the next
  // person at a shared computer chats as the previous user. A 4xx means there
  // is nothing to end; a revoke that did not get through keeps the mark, and
  // this page goes without a chat rather than with someone else's.
  if (document.cookie.split('; ').includes('trusend_signed_out=1')) {
    const ended = await fetch(`${apiUrl}/public/sdk/session/revoke`, {
      method: 'POST',
      credentials: 'include',
      keepalive: true,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ appId }),
    }).then(
      ({ status }) => status < 500 && status !== 429,
      () => false,
    );
    if (!ended) return;
    document.cookie = `trusend_signed_out=; Max-Age=0; Path=${cookiePath}`;
  }

  // The plugin's REST route: WordPress vouches for the signed-in user. `{}`
  // means no token, and so does any failure — a stale nonce on a cached page
  // included: the user then chats anonymously, never not at all.
  const visitorToken = () =>
    fetch(tokenUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-WP-Nonce': nonce },
    })
      .then((response) => (response.ok ? response.json() : {}))
      .then((body) => (typeof body.token === 'string' ? body.token : null))
      .catch(() => null);

  // Decided BEFORE init: SDKs before CHA-1765 turned the anonymous sign-in
  // off whenever a tokenProvider was set, so one that answered null left the
  // user with no chat. Deciding here works with every widget version.
  const token = tokenUrl ? await visitorToken() : null;
  // The SDK asks on connect: it gets this token, not a second mint.
  let prefetched = token;
  const tokenProvider = () => {
    const first = prefetched;
    prefetched = null;
    return first ? Promise.resolve(first) : visitorToken();
  };
  await import(widgetUrl);
  // `page` (CHA-1916): what WordPress knows about this page; null leaves it to
  // the widget, which reads the address.
  window.NervChat?.init(
    token ? { appId, page, tokenProvider } : { appId, page },
  );
})();
