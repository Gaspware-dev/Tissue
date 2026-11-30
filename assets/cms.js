// The studio loads this file. It stays small and never changes, because the
// studio caches plugin assets for an hour under a URL with no version: after
// an update, a cached copy of the real code would not match the new workspace.
// So the real code loads from a URL that changes with every build.
export default async function boot(sneeze) {
  let build = '';
  try {
    const me = await sneeze.api(`api/plugin/${sneeze.plugin.id}/me`);
    build = (me && me.build) || '';
  } catch {
    build = '';
  }
  const url = new URL(`cms-app.js?v=${encodeURIComponent(build || String(Date.now()))}`, import.meta.url);
  const app = await import(url.href);
  return app.default(sneeze);
}
