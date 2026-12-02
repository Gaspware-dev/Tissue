// The CMS Settings page: keys and servers for the outside services.
export default function boot(sneeze) {
  const root = document.getElementById('cms-settings');
  if (!root) return;
  const call = (path, options) => sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const clear = new Set();

  const render = (groups) => {
    clear.clear();
    root.innerHTML = `<h2>CMS Settings</h2>
      <p class="muted">Connect posts to outside services. Keys are stored encrypted and never shown again. Nothing here ends up on the published site.</p>
      <form class="cms-settings__form" novalidate>
        ${groups.map((group, g) => `<fieldset class="cms-settings__group"><legend>${esc(group.title)}</legend>
          <p class="muted">${esc(group.help)}</p>
          ${group.fields.map((f, i) => {
            const id = `cms-set-${g}-${i}`;
            if (f.type === 'secret') {
              return `<div class="contact-form__field"><label for="${id}">${esc(f.label)}</label>
                <input type="password" id="${id}" data-key="${esc(f.key)}" autocomplete="new-password" placeholder="${f.set ? 'Saved. Type to replace.' : ''}">
                ${f.set ? `<button type="button" class="btn btn--ghost btn--sm" data-clear="${esc(f.key)}">Remove saved key</button>` : ''}</div>`;
            }
            return `<div class="contact-form__field"><label for="${id}">${esc(f.label)}</label>
              <input type="text" id="${id}" data-key="${esc(f.key)}" value="${esc(f.value)}" placeholder="${esc(f.placeholder || '')}" autocomplete="off"></div>`;
          }).join('')}</fieldset>`).join('')}
        <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Save settings</button> <span class="muted" data-status role="status"></span></div>
      </form>`;
  };

  const load = async () => {
    try {
      const data = await call('settings');
      render(data.groups || []);
    } catch (error) {
      root.innerHTML = `<p class="muted">Could not load settings: ${esc(error.message)}</p>`;
    }
  };

  root.addEventListener('click', (event) => {
    const button = event.target.closest('[data-clear]');
    if (!button) return;
    clear.add(button.dataset.clear);
    button.replaceWith(Object.assign(document.createElement('span'), { className: 'muted', textContent: 'Will be removed when you save.' }));
  });

  root.addEventListener('submit', async (event) => {
    event.preventDefault();
    const values = {};
    root.querySelectorAll('[data-key]').forEach((input) => { values[input.dataset.key] = input.value; });
    const status = root.querySelector('[data-status]');
    try {
      const data = await call('settings', { method: 'POST', body: JSON.stringify({ values, clear: [...clear] }) });
      render(data.groups || []);
      const next = root.querySelector('[data-status]');
      if (next) next.textContent = 'Saved.';
    } catch (error) {
      if (status) status.textContent = `Not saved: ${error.message}`;
    }
  });

  load();
}
