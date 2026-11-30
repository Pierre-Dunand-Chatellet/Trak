const VERSION = "trak-2026-11-30";
const FICHIERS = [
  "trak.html",
  "manifest.json",
  "fonts/fonts.css",
  "fonts/GochiHand-latin.woff2",
  "fonts/SchibstedGrotesk-latin.woff2",
  "fonts/SchibstedGrotesk-latin-ext.woff2",
  "Image/favicon.svg",
  "Image/favicon-32.png",
  "Image/apple-touch-icon.png",
  "Image/icone-512.png"
];

self.addEventListener("install", (ev) => {
  ev.waitUntil(caches.open(VERSION).then((c) => c.addAll(FICHIERS)).then(() => self.skipWaiting()));
});

self.addEventListener("activate", (ev) => {
  ev.waitUntil(caches.keys()
    .then((cles) => Promise.all(cles.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

function reseauAvecDelai(requete, ms) {
  return new Promise((ok, ko) => {
    const minuterie = setTimeout(() => ko(new Error("delai")), ms);
    fetch(requete).then((r) => { clearTimeout(minuterie); ok(r); }, (e) => { clearTimeout(minuterie); ko(e); });
  });
}

self.addEventListener("fetch", (ev) => {
  const req = ev.request;
  const url = new URL(req.url);
  if (req.method !== "GET" || url.origin !== self.location.origin || url.pathname.includes("/api/")) return;

  if (url.pathname.endsWith("/trak.html")) {
    ev.respondWith(
      reseauAvecDelai(req, 4000)
        .then((r) => {
          if (r.ok) { const copie = r.clone(); caches.open(VERSION).then((c) => c.put("trak.html", copie)); }
          return r;
        })
        .catch(() => caches.match("trak.html"))
    );
    return;
  }

  ev.respondWith(caches.match(req, { ignoreSearch: true }).then((r) => r || fetch(req)));
});
