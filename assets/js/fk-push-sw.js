/**
 * Feuer-Kontaktform – service worker for browser notifications (Web-Push).
 * It only shows notices sent by the plugin and opens the ticket on click.
 * It does not cache pages or intercept requests.
 */
/* eslint-env serviceworker */
'use strict';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (event) { event.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (event) {
  var data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'Ticket-Desk', body: event.data ? event.data.text() : '' }; }
  var title = data.title || 'Ticket-Desk';
  event.waitUntil(self.registration.showNotification(title, {
    body: data.body || '',
    tag: data.tag || undefined,
    renotify: !!data.tag,
    data: { url: data.url || '' },
    lang: 'de'
  }));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var url = (event.notification.data && event.notification.data.url) || '';
  if (!url) { return; }
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
    for (var i = 0; i < clients.length; i++) {
      if (clients[i].url === url && 'focus' in clients[i]) { return clients[i].focus(); }
    }
    return self.clients.openWindow(url);
  }));
});
