/**
 * "Recently viewed products": the product page adds its product to the visitor's list (cookie wsc_recent, product
 * uids newest first, at most 12, 30 days). Runs only on product pages, and only when the site setting
 * commerce.recentlyViewed is on (the template then includes this file). The cached page stays the same for everybody;
 * the plugin "RecentlyViewed" reads the cookie on the server.
 */
(() => {
  const marker = document.querySelector('[data-wsc-recent-product]');
  if (!marker) {
    return;
  }
  const uid = String(parseInt(marker.dataset.wscRecentProduct, 10) || '');
  if (!uid) {
    return;
  }
  const name = 'wsc_recent';
  const max = 12;
  const current = (document.cookie.split('; ').find((c) => c.startsWith(name + '=')) || '').slice(name.length + 1);
  const list = current.split('-').filter((u) => /^\d+$/.test(u) && u !== uid);
  list.unshift(uid);
  const secure = location.protocol === 'https:' ? '; Secure' : '';
  document.cookie = `${name}=${list.slice(0, max).join('-')}; Path=/; Max-Age=${30 * 86400}; SameSite=Lax${secure}`;
})();
