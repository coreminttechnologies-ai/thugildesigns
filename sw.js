'use strict';
self.addEventListener('push', event => {
  let data = {};
  try { data = event.data.json(); } catch (_) {}
  event.waitUntil(self.registration.showNotification(data.title || 'New Thugil Designs order', {
    body: data.body || 'Open Store admin to review the latest order.',
    tag: data.tag || 'thugil-order', icon: new URL('img/logo.png', self.registration.scope).href,
    data: { url: new URL('index.html#admin', self.registration.scope).href }
  }));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const target = new URL('index.html#admin',self.registration.scope).href;
  event.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(async all => {
    for (const client of all) if (client.url.startsWith(self.registration.scope)) {
      await client.navigate(target); return client.focus();
    }
    return clients.openWindow(target);
  }));
});
