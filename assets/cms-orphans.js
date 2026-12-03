// Files in posts/ with no post, and posts whose file is gone. Loaded by cms-app.js.
const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export default function wireOrphans({ root, call, note, loadPosts, confirm }) {
  const box = root.querySelector('#cms-orphans');
  if (!box || box.dataset.booted === '1') return;
  box.dataset.booted = '1';
  const out = box.querySelector('[data-orphans-list]');
  const scan = box.querySelector('[data-orphans-scan]');
  let report = { files: [], missing: [] };

  const kindLabel = { file: 'Hand-made file', leftover: 'Left by a deleted post' };
  const render = () => {
    const files = report.files;
    const missing = report.missing;
    if (!files.length && !missing.length) {
      out.innerHTML = '<p class="muted">Every file in posts/ belongs to a post, and every live post has its file.</p>';
      return;
    }
    let html = '';
    if (files.length) {
      html += `<p class="muted">${files.length} ${files.length === 1 ? 'file' : 'files'} in posts/ with no post. Adopting turns a file into a post at the same address. Deleting keeps a backup.</p>
        <div class="cms-io__row"><button type="button" class="btn btn--ghost btn--sm" data-bulk="adopt">Adopt selected</button>
        <button type="button" class="btn btn--ghost btn--sm" data-bulk="delete">Delete selected</button>
        <button type="button" class="btn btn--ghost btn--sm" data-bulk="ignore">Ignore selected</button></div>
        <table class="cms-table"><thead><tr><th><input type="checkbox" data-all aria-label="Select all"></th><th>File</th><th>Title</th><th></th></tr></thead><tbody>`;
      html += files.map((row) => `<tr${row.ignored ? ' class="is-ignored"' : ''}>
        <td><input type="checkbox" data-file="${esc(row.name)}" aria-label="Select ${esc(row.name)}"></td>
        <td><a href="${esc(row.url)}" target="_blank" rel="noopener">${esc(row.path)}</a><br><span class="muted">${esc(kindLabel[row.kind] || row.kind)}${row.ignored ? ' · ignored' : ''}</span></td>
        <td>${esc(row.title)}</td>
        <td class="cms-actions"><button type="button" class="btn btn--ghost btn--sm" data-act="adopt" data-name="${esc(row.name)}">Adopt</button>
          <button type="button" class="btn btn--ghost btn--sm" data-act="${row.ignored ? 'unignore' : 'ignore'}" data-name="${esc(row.name)}">${row.ignored ? 'Stop ignoring' : 'Ignore'}</button>
          <button type="button" class="btn btn--ghost btn--sm" data-act="delete" data-name="${esc(row.name)}">Delete</button></td></tr>`).join('');
      html += '</tbody></table>';
    }
    if (missing.length) {
      html += `<p class="muted">${missing.length === 1 ? 'A live post has' : `${missing.length} live posts have`} no file on the site.</p>
        <table class="cms-table"><tbody>${missing.map((row) => `<tr><td>${esc(row.title)}<br><span class="muted">${esc(row.path)}</span></td>
        <td class="cms-actions"><button type="button" class="btn btn--ghost btn--sm" data-rebuild="${row.id}">Rebuild file</button></td></tr>`).join('')}</tbody></table>`;
    }
    out.innerHTML = html;
  };

  const run = async (action, files) => {
    if (action === 'delete' && !(await confirm(`Delete ${files.length === 1 ? files[0] + '.html' : files.length + ' files'} from posts/? A backup is kept.`, 'Delete'))) return;
    try {
      const data = await call('posts/orphans', { method: 'POST', body: JSON.stringify({ action, files }) });
      report = data.report || report;
      render();
      if (action === 'adopt') await loadPosts();
      const verb = { adopt: 'Adopted', delete: 'Deleted', ignore: 'Ignored', unignore: 'No longer ignoring' }[action];
      note(`${verb} ${data.done} ${data.done === 1 ? 'file' : 'files'}${data.errors?.length ? `. ${data.errors.slice(0, 2).join('; ')}` : ''}`, !!data.errors?.length && !data.done);
    } catch (error) {
      note(error.message || 'That did not work', true);
    }
  };

  const load = async () => {
    out.innerHTML = '<p class="muted">Scanning posts/…</p>';
    try {
      report = await call('posts/orphans');
      render();
    } catch (error) {
      out.innerHTML = '';
      note(error.message || 'Could not scan posts/', true);
    }
  };

  scan?.addEventListener('click', load);
  out.addEventListener('change', (event) => {
    if (event.target.matches('[data-all]')) {
      out.querySelectorAll('[data-file]').forEach((box2) => { box2.checked = event.target.checked; });
    }
  });
  out.addEventListener('click', async (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.dataset.act) return run(button.dataset.act, [button.dataset.name]);
    if (button.dataset.bulk) {
      const files = Array.from(out.querySelectorAll('[data-file]:checked')).map((item) => item.dataset.file);
      if (!files.length) return note('Tick the files first', true);
      return run(button.dataset.bulk, files);
    }
    if (button.dataset.rebuild) {
      try {
        const data = await call('posts/orphans', { method: 'POST', body: JSON.stringify({ action: 'rebuild', ids: [Number(button.dataset.rebuild)] }) });
        report = data.report || report;
        render();
        note('Rebuilt the file');
      } catch (error) {
        note(error.message || 'Could not rebuild', true);
      }
    }
  });
}
