let studioBridge = null;

/** Sneeze's own confirmation dialog (API 7). */
const askConfirm = (message, confirmLabel) => studioBridge.studio.confirm(message, confirmLabel ? { confirmLabel } : {});

export default async function boot(sneeze) {
  studioBridge = sneeze;
  const editors = studioEditors(sneeze);
  const workspace = document.getElementById('cms-workspace');
  if (workspace && workspace.dataset.booted !== '1') {
    workspace.dataset.booted = '1';
    wireWorkspace(sneeze, workspace, editors);
  }
  const bind = document.getElementById('cms-bind');
  if (bind && bind.dataset.booted !== '1') {
    bind.dataset.booted = '1';
    wireBind(sneeze, bind);
  }
  const dashboard = document.querySelector('[data-cms-dashboard]');
  if (dashboard && dashboard.dataset.booted !== '1') {
    dashboard.dataset.booted = '1';
    wireDashboard(sneeze, dashboard);
  }
  const sideTab = document.querySelector('[data-cms-sidetab]');
  if (sideTab && sideTab.dataset.booted !== '1') {
    sideTab.dataset.booted = '1';
    wireSideTab(sneeze, sideTab);
  }
  const pagePanel = document.getElementById('cms-page-panel');
  if (pagePanel && pagePanel.dataset.booted !== '1') {
    pagePanel.dataset.booted = '1';
    wirePagePanel(sneeze, pagePanel);
  }
}

// True when a block tree has a block that lists posts.
const POST_BLOCKS = ['cms-latest-posts', 'cms-tag-list', 'cms-archive', 'cms-list'];
function showsPosts(blocks) {
  return (blocks || []).some((block) => {
    const slug = String(block?.block_type?.slug || block?.slug || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
    return POST_BLOCKS.includes(slug) || showsPosts(block?.children);
  });
}

// The CMS box in the page settings: says whether the open page is on posts.html or shows
// posts, and confirms after a publish that the post lists followed.
function wirePagePanel(sneeze, root) {
  const state = root.querySelector('[data-cms-page-state]');
  const blocks = root.querySelector('[data-cms-page-blocks]');
  const owner = root.querySelector('[data-cms-page-owner]');
  const list = root.querySelector('[data-cms-page-list]');
  sneeze.api(`api/plugin/${sneeze.plugin.id}/me`).then((me) => {
    if (list && me?.posts_url) list.href = me.posts_url;
  }).catch(() => {});

  const listed = () => !!sneeze.studio.getPageField('list_as_post');
  const fill = (page) => {
    if (!page) return;
    const meta = page.meta?.[sneeze.plugin.id] || {};
    const on = listed();
    if (state) {
      state.textContent = on
        ? `Listed on posts.html${meta.post_date ? ` (dated ${meta.post_date})` : ''}. Publish the page to update the list, feeds and tag pages.`
        : 'Tick “List on posts.html” to show this page with the posts.';
    }
    if (blocks) blocks.hidden = !(showsPosts(page.blocks) || meta.shows_posts);
    if (owner) owner.hidden = String(page.slug || '') !== 'posts';
  };
  sneeze.studio.on('page', fill);
  sneeze.studio.on('saved', fill);
  sneeze.studio.on('publish', ({ page } = {}) => {
    if (page && listed()) {
      sneeze.studio.notify('posts.html, the feeds and the tag pages now include this page.');
    }
  });
  fill(sneeze.studio.getState?.()?.page);
}

function wireWorkspace(sneeze, root, editors) {
  const status = root.querySelector('#cms-status');
  const $ = (selector) => root.querySelector(selector);
  const posts = [];
  let trash = [];
  let trashCount = 0;
  let sources = [];
  let mediaPick = null;
  let body = null;
  let me = {};

  const note = (message, isError = false) => {
    if (status) status.textContent = message || '';
    sneeze.studio.notify(message, isError);
  };

  let toastTimer = 0;
  const toast = (message, undo = null, label = 'Undo') => {
    let el = $('#cms-toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'cms-toast';
      el.className = 'cms-toast';
      el.setAttribute('role', 'status');
      root.appendChild(el);
    }
    el.textContent = '';
    const text = document.createElement('span');
    text.textContent = message;
    el.appendChild(text);
    if (undo) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn btn--ghost btn--sm';
      button.textContent = label;
      button.addEventListener('click', async () => {
        el.hidden = true;
        try {
          await undo();
        } catch (error) {
          note(error.message || 'Undo failed', true);
        }
      });
      el.appendChild(button);
    }
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 8000);
  };

  const call = async (path, options) => {
    const data = await sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
    if (data && data.ok === false) {
      throw new Error(data.error || 'Request failed');
    }
    return data;
  };

  // The segmented buttons are tabs: keep role and aria-selected in step with the highlighted one.
  const syncTabs = () => {
    root.querySelectorAll('[role="tablist"] > button').forEach((button) => {
      button.setAttribute('role', 'tab');
      button.setAttribute('aria-selected', String(button.classList.contains('is-active')));
    });
  };
  syncTabs();
  new MutationObserver(syncTabs).observe(root, { subtree: true, attributes: true, attributeFilter: ['class'] });

  let design = null;
  const showTab = (name) => {
    root.querySelectorAll('#cms-tabs button').forEach((item) => {
      item.classList.toggle('is-active', item.dataset.cmsTab === name);
    });
    root.querySelectorAll('.cms-panel').forEach((panel) => {
      panel.classList.toggle('is-active', panel.id === `cms-panel-${name}`);
    });
    if (name === 'design' && design) design.open();
  };

  $('#cms-tabs')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cms-tab]');
    if (!button || button.hidden) return;
    showTab(button.dataset.cmsTab);
  });

  root.addEventListener('click', (event) => {
    const link = event.target.closest('[data-cms-goto]');
    if (!link) return;
    event.preventDefault();
    showTab(link.dataset.cmsGoto);
  });

  const setAdmin = (isAdmin) => {
    root.querySelectorAll('[data-cms-admin]').forEach((el) => {
      el.hidden = !isAdmin;
    });
  };

  // ---------------------------------------------------------------- post list

  const FILTER_KEY = 'tissue.cms.filter';
  let filter = 'all';
  try {
    const stored = window.localStorage.getItem(FILTER_KEY);
    if (stored && /^(all|published|scheduled|draft|pinned|attention)$/.test(stored)) filter = stored;
  } catch {
    filter = 'all';
  }
  let search = '';
  let termFilter = '';
  let dateFrom = '';
  let dateTo = '';
  let sortKey = '';
  let sortDir = 1;
  let lastChecked = null;
  const selected = new Set();
  const isScheduled = (post) => post.status === 'published' && !!post.scheduled;
  const isLive = (post) => post.status === 'published' && !post.scheduled;
  const FILTERS = {
    all: () => true,
    published: isLive,
    scheduled: isScheduled,
    draft: (post) => post.status !== 'published',
    pinned: (post) => !!post.pinned,
    // Edits kept only in this browser, or a post dated to go live that never reached the site.
    attention: (post) => !!localDraft(Number(post.id)) || (post.status === 'published' && !post.scheduled && !post.file),
  };
  const matchesTerm = (post) => {
    if (!termFilter) return true;
    const [kind, name] = [termFilter.slice(0, termFilter.indexOf(':')), termFilter.slice(termFilter.indexOf(':') + 1)];
    if (kind === 'series') return post.series === name;
    return (kind === 'tag' ? post.tags : post.categories || []).includes(name);
  };
  const matchesDate = (post) => {
    if (!dateFrom && !dateTo) return true;
    const day = String(post.published_at || post.updated_at || '').slice(0, 10);
    return !!day && (!dateFrom || day >= dateFrom) && (!dateTo || day <= dateTo);
  };
  const matchesSearch = (post) => {
    if (!search) return true;
    const hay = [post.title, post.slug, post.series, ...(post.tags || []), ...(post.categories || []), post.author_name]
      .join(' ').toLowerCase();
    return search.split(/\s+/).every((word) => hay.includes(word));
  };
  const SORTS = {
    title: (a, b) => String(a.title || '').localeCompare(String(b.title || ''), undefined, { sensitivity: 'base' }),
    status: (a, b) => (isScheduled(a) ? 'b' : a.status === 'published' ? 'c' : 'a').localeCompare(isScheduled(b) ? 'b' : b.status === 'published' ? 'c' : 'a'),
    date: (a, b) => String(a.published_at || a.updated_at || '').localeCompare(String(b.published_at || b.updated_at || '')),
  };
  const visibleRows = () => {
    const rows = (filter === 'trash' ? trash : posts.filter(FILTERS[filter] || FILTERS.all)).filter(matchesSearch).filter(matchesTerm).filter(matchesDate);
    if (sortKey && SORTS[sortKey]) rows.sort((a, b) => sortDir * SORTS[sortKey](a, b));
    return rows;
  };
  const renderSort = () => {
    root.querySelectorAll('#cms-post-table [data-sort]').forEach((button) => {
      const on = button.dataset.sort === sortKey;
      button.closest('th')?.setAttribute('aria-sort', on ? (sortDir > 0 ? 'ascending' : 'descending') : 'none');
      button.classList.toggle('is-sorted', on);
      button.dataset.dir = on ? (sortDir > 0 ? '↑' : '↓') : '';
    });
  };
  // Click a header: first sort, then reverse, then back to the default order.
  $('#cms-post-table')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-sort]');
    if (!button) return;
    const key = button.dataset.sort;
    if (sortKey !== key) {
      sortKey = key;
      sortDir = key === 'date' ? -1 : 1;
    } else if ((key === 'date') === (sortDir < 0)) {
      sortDir = -sortDir;
    } else {
      sortKey = '';
      sortDir = 1;
    }
    renderPosts();
  });

  const statusLabel = (post) => {
    if (filter === 'trash') return `In trash, deleted ${formatDay(post.purge_at)}`;
    if (isScheduled(post)) return `Scheduled for ${formatWhen(post.published_at)}`;
    return post.status === 'published' ? 'Published' : 'Draft';
  };

  const renderCounts = () => {
    const counts = {
      all: posts.length,
      published: posts.filter(isLive).length,
      scheduled: posts.filter(isScheduled).length,
      draft: posts.filter(FILTERS.draft).length,
      pinned: posts.filter(FILTERS.pinned).length,
      attention: posts.filter(FILTERS.attention).length,
      trash: trashCount,
    };
    root.querySelectorAll('[data-count]').forEach((el) => {
      const n = counts[el.dataset.count] || 0;
      el.textContent = n ? String(n) : '';
    });
    const terms = new Set();
    const series = new Set();
    posts.forEach((post) => {
      (post.categories || []).forEach((name) => terms.add(name));
      (post.tags || []).forEach((name) => terms.add(name));
      if (post.series) series.add(post.series);
    });
    fillTermFilter(posts);
    fillDatalist($('#cms-term-list'), [...terms, ...series]);
    fillDatalist($('#cms-series-list'), [...series]);
  };

  function fillTermFilter(rows) {
    const select = $('#cms-filter-term');
    if (!select) return;
    const groups = { category: new Set(), tag: new Set(), series: new Set() };
    rows.forEach((post) => {
      (post.categories || []).forEach((name) => groups.category.add(name));
      (post.tags || []).forEach((name) => groups.tag.add(name));
      if (post.series) groups.series.add(post.series);
    });
    const label = { category: 'Categories', tag: 'Tags', series: 'Series' };
    select.innerHTML = '<option value="">Any category, tag or series</option>' + Object.keys(groups).filter((kind) => groups[kind].size).map((kind) => `<optgroup label="${label[kind]}">`
      + [...groups[kind]].sort((a, b) => a.localeCompare(b)).map((name) => `<option value="${kind}:${escapeHtml(name)}">${escapeHtml(name)}</option>`).join('') + '</optgroup>').join('');
    select.value = termFilter;
    if (select.value !== termFilter) termFilter = select.value;
  }
  const syncFilterUi = () => {
    root.querySelectorAll('#cms-post-filter [data-filter]').forEach((el) => el.classList.toggle('is-active', el.dataset.filter === filter));
    const any = !!(termFilter || dateFrom || dateTo);
    $('#cms-filter-reset').hidden = !any;
  };
  $('#cms-filter-term')?.addEventListener('change', (event) => {
    termFilter = event.target.value;
    syncFilterUi();
    renderPosts();
  });
  $('#cms-filter-from')?.addEventListener('change', (event) => { dateFrom = event.target.value; syncFilterUi(); renderPosts(); });
  $('#cms-filter-to')?.addEventListener('change', (event) => { dateTo = event.target.value; syncFilterUi(); renderPosts(); });
  $('#cms-filter-reset')?.addEventListener('click', () => {
    termFilter = '';
    dateFrom = '';
    dateTo = '';
    $('#cms-filter-term').value = '';
    $('#cms-filter-from').value = '';
    $('#cms-filter-to').value = '';
    syncFilterUi();
    renderPosts();
  });

  const BULK_ACTIONS = [
    ['', 'Bulk action…'],
    ['publish', 'Publish'],
    ['unpublish', 'Unpublish (back to draft)'],
    ['pin', 'Pin to the top'],
    ['unpin', 'Unpin'],
    ['add_tag', 'Add a tag…'],
    ['remove_tag', 'Remove a tag…'],
    ['add_category', 'Add a category…'],
    ['set_category', 'Set the category…'],
    ['set_series', 'Put in a series…'],
    ['trash', 'Move to trash'],
  ];
  const TRASH_ACTIONS = [
    ['', 'Bulk action…'],
    ['restore', 'Restore as drafts'],
    ['purge', 'Delete for good'],
  ];
  const NEEDS_VALUE = {
    add_tag: 'Tag', remove_tag: 'Tag', add_category: 'Category', set_category: 'Category', set_series: 'Series name (empty takes them out)',
  };

  const renderBulk = () => {
    const bar = $('#cms-bulk');
    const actions = $('#cms-bulk-action');
    const ids = visibleRows().map((post) => Number(post.id));
    [...selected].forEach((id) => { if (!ids.includes(id)) selected.delete(id); });
    bar.hidden = selected.size === 0;
    $('#cms-bulk-count').textContent = `${selected.size} selected`;
    const wanted = filter === 'trash' ? TRASH_ACTIONS : BULK_ACTIONS;
    if (actions.dataset.mode !== (filter === 'trash' ? 'trash' : 'posts')) {
      actions.dataset.mode = filter === 'trash' ? 'trash' : 'posts';
      actions.innerHTML = wanted.map(([value, label]) => `<option value="${value}">${escapeHtml(label)}</option>`).join('');
      updateBulkValue();
    }
    const all = $('#cms-select-all');
    all.checked = ids.length > 0 && ids.every((id) => selected.has(id));
    all.indeterminate = !all.checked && ids.some((id) => selected.has(id));
  };

  function updateBulkValue() {
    const action = $('#cms-bulk-action').value;
    const input = $('#cms-bulk-value');
    input.hidden = !NEEDS_VALUE[action];
    input.placeholder = NEEDS_VALUE[action] || '';
    input.setAttribute('list', action === 'set_series' ? 'cms-series-list' : 'cms-term-list');
  }

  const renderPosts = () => {
    const list = $('#cms-post-list');
    if (!list) return;
    const rows = visibleRows();
    list.innerHTML = '';
    rows.forEach((post) => {
      const tr = document.createElement('tr');
      const id = Number(post.id);
      tr.className = selected.has(id) ? 'is-selected' : '';
      const badges = [];
      if (post.pinned) badges.push('<span class="cms-badge cms-badge--pin">Pinned</span>');
      if (post.series) badges.push(`<span class="cms-badge">${escapeHtml(post.series)}</span>`);
      if (filter !== 'trash' && localDraft(id)) badges.push('<span class="cms-badge cms-badge--warn" title="Edits that were not saved are kept in this browser">Unsaved edits</span>');
      const terms = [...(post.categories || []), ...(post.tags || []).map((tag) => `#${tag}`)].join(', ');
      const title = filter === 'trash'
        ? `<span class="cms-table__title">${escapeHtml(post.title || '(no title)')}</span>`
        : `<button type="button" class="cms-table__title" data-open="${id}">${escapeHtml(post.title || '(no title)')}</button>`;
      const actions = filter === 'trash'
        ? `<span class="cms-table__actions"><button type="button" class="btn btn--ghost btn--sm" data-restore="${id}">Restore</button><button type="button" class="btn btn--ghost btn--sm" data-purge="${id}">Delete for good</button></span>`
        : `<span class="cms-table__actions"><button type="button" class="btn btn--ghost btn--sm" data-duplicate="${id}">Duplicate</button>`
          + (isLive(post) && post.address ? `<a class="btn btn--ghost btn--sm" href="${escapeHtml(post.address)}" target="_blank" rel="noopener">View live</a>` : '')
          + `<button type="button" class="btn btn--ghost btn--sm" data-trash="${id}">Move to trash</button></span>`;
      tr.innerHTML = `<td class="cms-table__check"><input type="checkbox" data-select="${id}" aria-label="Select ${escapeHtml(post.title)}"${selected.has(id) ? ' checked' : ''}></td>`
        + `<td>${title}${badges.length ? `<span class="cms-badges">${badges.join('')}</span>` : ''}${actions}</td>`
        + `<td class="cms-table__status cms-status--${filter === 'trash' ? 'trash' : (isScheduled(post) ? 'scheduled' : post.status)}">${escapeHtml(statusLabel(post))}</td>`
        + `<td class="cms-table__hide-sm muted">${escapeHtml(terms)}</td>`
        + `<td class="muted">${escapeHtml(formatDay(filter === 'trash' ? post.trashed_at : (post.published_at || post.updated_at)))}</td>`;
      list.appendChild(tr);
    });
    const empty = $('#cms-post-empty');
    empty.hidden = rows.length > 0;
    const narrowed = !!(search || termFilter || dateFrom || dateTo);
    if (!rows.length && !narrowed && filter === 'all' && !posts.length) {
      empty.innerHTML = '<strong>No posts yet.</strong> Write the first one, or bring posts over from another site.'
        + ' <button type="button" class="btn btn--primary btn--sm" data-cms-empty="new">New post</button>'
        + ' <button type="button" class="btn btn--ghost btn--sm" data-cms-empty="import">Import posts</button>';
    } else {
      empty.textContent = narrowed ? 'No posts match the search or filters.' : (filter === 'trash' ? 'The trash is empty.' : (filter === 'attention' ? 'Nothing needs attention.' : 'No posts here.'));
    }
    $('#cms-trash-note').hidden = filter !== 'trash';
    $('#cms-empty-trash').hidden = trash.length === 0;
    renderCounts();
    renderBulk();
    renderSort();
  };

  const loadTrash = async () => {
    const data = await call('posts/trash');
    trash = data.posts || [];
    trashCount = trash.length;
  };

  const loadFound = async () => {
    const box = $('#cms-found');
    const list = $('#cms-found-list');
    if (!box || !list) return;
    const data = await call('posts/files');
    const files = data.files || [];
    list.innerHTML = '';
    files.forEach((file) => {
      const li = document.createElement('li');
      li.innerHTML = `<strong>${escapeHtml(file.title)}</strong><span class="muted">${escapeHtml(file.file)} · ${escapeHtml(file.published_at)}</span>`;
      list.appendChild(li);
    });
    box.hidden = files.length === 0;
  };

  const loadPosts = async () => {
    const data = await call('posts');
    posts.splice(0, posts.length, ...(data.posts || []));
    trashCount = Number(data.trash_count || 0);
    if (filter === 'trash') await loadTrash();
    syncFilterUi();
    renderPosts();
    loadFound().catch(() => {});
  };

  $('#cms-post-filter')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-filter]');
    if (!button) return;
    filter = button.dataset.filter;
    syncFilterUi();
    try {
      if (filter === 'trash') window.localStorage.removeItem(FILTER_KEY);
      else window.localStorage.setItem(FILTER_KEY, filter);
    } catch {
      // The choice just is not remembered.
    }
    selected.clear();
    if (filter === 'trash') {
      try {
        await loadTrash();
      } catch (error) {
        note(error.message || 'Could not load the trash', true);
      }
    }
    renderPosts();
  });

  $('#cms-post-empty')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cms-empty]');
    if (!button) return;
    if (button.dataset.cmsEmpty === 'new') openEditor(0);
    else setIo(true);
  });
  const setIo = (on) => {
    $('#cms-io').hidden = !on;
    $('#cms-toggle-io')?.setAttribute('aria-expanded', String(on));
    if (on) $('#cms-import-file')?.focus();
  };
  $('#cms-toggle-io')?.addEventListener('click', () => setIo($('#cms-io').hidden));

  $('#cms-post-search')?.addEventListener('input', (event) => {
    search = event.target.value.trim().toLowerCase();
    renderPosts();
  });

  // A change event carries no modifier keys, so the click before it tells whether Shift was held.
  let shiftHeld = false;
  $('#cms-post-list')?.addEventListener('click', (event) => { shiftHeld = event.shiftKey; }, true);
  $('#cms-post-list')?.addEventListener('change', (event) => {
    const box = event.target.closest('[data-select]');
    if (!box) return;
    const id = Number(box.dataset.select);
    const ids = visibleRows().map((post) => Number(post.id));
    if (shiftHeld && lastChecked !== null && ids.includes(lastChecked)) {
      const [from, to] = [ids.indexOf(lastChecked), ids.indexOf(id)].sort((a, b) => a - b);
      ids.slice(from, to + 1).forEach((item) => (box.checked ? selected.add(item) : selected.delete(item)));
      lastChecked = id;
      renderPosts();
      return;
    }
    lastChecked = id;
    if (box.checked) selected.add(id);
    else selected.delete(id);
    box.closest('tr')?.classList.toggle('is-selected', box.checked);
    renderBulk();
  });

  $('#cms-select-all')?.addEventListener('change', (event) => {
    visibleRows().forEach((post) => {
      if (event.target.checked) selected.add(Number(post.id));
      else selected.delete(Number(post.id));
    });
    renderPosts();
  });

  $('#cms-bulk-action')?.addEventListener('change', updateBulkValue);
  $('#cms-bulk-clear')?.addEventListener('click', () => {
    selected.clear();
    renderPosts();
  });

  $('#cms-bulk-apply')?.addEventListener('click', async () => {
    const action = $('#cms-bulk-action').value;
    const value = $('#cms-bulk-value').value.trim();
    if (!action) {
      note('Pick an action first', true);
      return;
    }
    if (NEEDS_VALUE[action] && !value && action !== 'set_series') {
      note(`Type a ${NEEDS_VALUE[action].toLowerCase()} first`, true);
      $('#cms-bulk-value').focus();
      return;
    }
    const ids = [...selected];
    if (action === 'purge' && !(await askConfirm(`Delete ${ids.length === 1 ? 'this post' : `these ${ids.length} posts`} for good? This cannot be undone.`, 'Delete'))) return;
    try {
      const data = await call('posts/bulk', { method: 'POST', body: JSON.stringify({ ids, action, value }) });
      selected.clear();
      $('#cms-bulk-value').value = '';
      if (filter === 'trash') await loadTrash();
      await loadPosts();
      const n = data.changed || 0;
      const what = `${n} ${n === 1 ? 'post' : 'posts'}`;
      const done = {
        publish: `Published ${what}`,
        unpublish: `${what} set back to draft${data.published ? ' and taken off the site' : ''}`,
        trash: `Moved ${what} to the trash. Publish posts to take them off the site.`,
        restore: `Restored ${what} as drafts`,
        purge: `Deleted ${what} for good`,
      }[action] || `Updated ${what}. Publish posts to update the site.`;
      note(n ? done : 'Nothing to change');
      if (n && action === 'trash') {
        toast(done, async () => {
          await call('posts/bulk', { method: 'POST', body: JSON.stringify({ ids, action: 'restore', value: '' }) });
          await loadPosts();
          note(`Restored ${what} as drafts`);
        });
      }
    } catch (error) {
      note(error.message || 'Bulk action failed', true);
    }
  });

  $('#cms-post-list')?.addEventListener('click', async (event) => {
    const open = event.target.closest('[data-open]');
    if (open) {
      openEditor(Number(open.dataset.open));
      return;
    }
    const restore = event.target.closest('[data-restore]');
    const purge = event.target.closest('[data-purge]');
    const duplicate = event.target.closest('[data-duplicate]');
    const trashRow = event.target.closest('[data-trash]');
    try {
      if (trashRow) {
        await trashWithUndo(Number(trashRow.dataset.trash));
      } else if (duplicate) {
        await duplicatePost(Number(duplicate.dataset.duplicate));
      } else if (restore) {
        const data = await call('posts/restore', { method: 'POST', body: JSON.stringify({ id: Number(restore.dataset.restore) }) });
        await loadTrash();
        await loadPosts();
        note(`Restored “${data.post?.title || ''}” as a draft`);
      } else if (purge) {
        if (!(await askConfirm('Delete this post for good? This cannot be undone.', 'Delete'))) return;
        await call(`posts/trash?id=${encodeURIComponent(purge.dataset.purge)}`, { method: 'DELETE' });
        await loadTrash();
        await loadPosts();
        note('Post deleted for good');
      }
    } catch (error) {
      note(error.message || 'That did not work', true);
    }
  });

  // Moving to the trash needs no confirmation: the toast offers Undo, and the trash keeps posts 30 days.
  const trashWithUndo = async (id, afterTrash = null) => {
    const post = posts.find((item) => Number(item.id) === id) || current;
    await call(`posts?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
    storeDraft(id, null);
    if (afterTrash) await afterTrash();
    else await loadPosts();
    const live = post?.status === 'published';
    const message = `Moved “${post?.title || 'the post'}” to the trash.${live ? ' Publish posts to take it off the site.' : ''}`;
    toast(message, async () => {
      await call('posts/restore', { method: 'POST', body: JSON.stringify({ id }) });
      await loadPosts();
      note('Restored as a draft');
    });
  };

  $('#cms-empty-trash')?.addEventListener('click', async () => {
    if (!(await askConfirm(`Delete all ${trash.length} posts in the trash for good? This cannot be undone.`, 'Delete all'))) return;
    try {
      await call('posts/trash?all=1', { method: 'DELETE' });
      await loadTrash();
      await loadPosts();
      note('Trash emptied');
    } catch (error) {
      note(error.message || 'Could not empty the trash', true);
    }
  });

  $('#cms-publish-posts')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const box = $('#cms-publish-result');
    button.disabled = true;
    button.textContent = 'Publishing…';
    try {
      const data = await call('posts/publish', { method: 'POST', body: '{}' });
      const count = data.posts?.length || 0;
      note(`Published ${count} ${count === 1 ? 'post' : 'posts'}`);
      const links = (data.posts || []).slice(0, 5).map((row) => `<a href="${escapeHtml(row.address || '#')}" target="_blank" rel="noopener">${escapeHtml(row.title || row.slug)}</a>`).join(', ');
      const warnings = (data.warnings || []).map((text) => `<li>${escapeHtml(text)}</li>`).join('');
      box.innerHTML = `<p><strong>Published ${count} ${count === 1 ? 'post' : 'posts'}</strong> with posts.html, the feeds, tag and category pages and the sitemap`
        + `${data.pages_republished ? `, and republished ${data.pages_republished} ${data.pages_republished === 1 ? 'page' : 'pages'} that list posts` : ''}.</p>`
        + (links ? `<p>${links}${count > 5 ? `, and ${count - 5} more` : ''}</p>` : '')
        + (warnings ? `<ul class="cms-publish-result__warnings">${warnings}</ul>` : '')
        + '<button type="button" class="btn btn--ghost btn--sm" data-cms-dismiss>Dismiss</button>';
      box.hidden = false;
      loadFound().catch(() => {});
    } catch (error) {
      note(error.message || 'Publish failed', true);
    } finally {
      button.disabled = false;
      button.textContent = 'Publish posts';
    }
  });
  $('#cms-publish-result')?.addEventListener('click', (event) => {
    if (event.target.closest('[data-cms-dismiss]')) $('#cms-publish-result').hidden = true;
  });

  // ------------------------------------------------- announce, newsletter, social image, comments
  const outsideNote = (text, isError = false) => {
    const el = $('#cms-outside-note');
    el.textContent = text;
    el.classList.toggle('is-bad', isError);
  };
  const announce = async (service) => {
    const id = Number($('#cms-post-id').value || 0);
    if (!id) return;
    const again = !!(current?.announced && current.announced[service]);
    if (again && !(await askConfirm(`This post was already announced on ${current.announced[service]}. Post it again?`, 'Post again'))) return;
    try {
      const data = await call('posts/announce', { method: 'POST', body: JSON.stringify({ id, services: [service], again }) });
      const result = data.results[service] || {};
      if (current) current.announced = data.announced || {};
      outsideNote(result.ok ? `Posted to ${service === 'mastodon' ? 'Mastodon' : 'Bluesky'}.` : (result.error || 'It did not work.'), !result.ok);
    } catch (error) {
      outsideNote(error.message || 'It did not work.', true);
    }
  };
  $('#cms-announce-mastodon')?.addEventListener('click', () => announce('mastodon'));
  $('#cms-announce-bluesky')?.addEventListener('click', () => announce('bluesky'));
  $('#cms-newsletter-draft')?.addEventListener('click', async () => {
    const id = Number($('#cms-post-id').value || 0);
    if (!id) return;
    try {
      await call('posts/newsletter', { method: 'POST', body: JSON.stringify({ id }) });
      outsideNote('A draft email was made at Buttondown. Nothing was sent.');
    } catch (error) {
      outsideNote(error.message || 'It did not work.', true);
    }
  });
  $('#cms-make-og')?.addEventListener('click', async () => {
    const id = Number($('#cms-post-id').value || 0);
    if (!id) return;
    try {
      const data = await call('posts/og-image', { method: 'POST', body: JSON.stringify({ id }) });
      $('#cms-post-og-image').value = data.path || '';
      current = data.post || current;
      outsideNote('A social image with the title was made and set.');
    } catch (error) {
      outsideNote(error.message || 'It did not work.', true);
    }
  });

  const renderComments = async () => {
    const list = $('#cms-comments-list');
    let rows = [];
    try {
      rows = (await call('comments?status=pending')).comments || [];
    } catch (error) {
      list.textContent = error.message || 'Comments could not be loaded.';
      return;
    }
    $('#cms-comments-count').textContent = rows.length ? String(rows.length) : '';
    list.innerHTML = rows.length ? rows.map((row) => `<li><strong>${escapeHtml(row.name)}</strong> on “${escapeHtml(row.post)}”<br>${escapeHtml(row.body)}<br>`
      + `<button type="button" class="btn btn--primary btn--sm" data-comment="${row.id}" data-act="approve">Approve</button> `
      + `<button type="button" class="btn btn--ghost btn--sm" data-comment="${row.id}" data-act="spam">Spam</button> `
      + `<button type="button" class="btn btn--ghost btn--sm" data-comment="${row.id}" data-act="delete">Delete</button></li>`).join('') : '<li class="muted">No comments are waiting.</li>';
  };
  $('#cms-toggle-comments')?.addEventListener('click', async () => {
    const panel = $('#cms-comments-panel');
    panel.hidden = !panel.hidden;
    if (!panel.hidden) await renderComments();
  });
  $('#cms-comments-list')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-comment]');
    if (!button) return;
    try {
      await call('comments/moderate', { method: 'POST', body: JSON.stringify({ id: Number(button.dataset.comment), action: button.dataset.act }) });
      await renderComments();
      note(button.dataset.act === 'approve' ? 'Approved. The post was updated.' : 'Done');
    } catch (error) {
      note(error.message || 'That did not work', true);
    }
  });

  // ------------------------------------------------- language, draft link, import and export
  const fillLanguages = (post) => {
    const langs = me.languages || [];
    const field = $('#cms-lang-field');
    const tr = $('#cms-translation-field');
    field.hidden = langs.length < 2;
    tr.hidden = langs.length < 2;
    if (langs.length < 2) return;
    $('#cms-post-lang').innerHTML = '<option value="">Default</option>' + langs.map((item) => `<option value="${escapeHtml(item.code)}">${escapeHtml(item.label)}</option>`).join('');
    $('#cms-post-lang').value = post.lang || '';
    const others = posts.filter((item) => Number(item.id) !== Number(post.id || 0));
    $('#cms-post-translation').innerHTML = '<option value="">Not a translation</option>' + others
      .map((item) => `<option value="${item.id}">${escapeHtml(item.title)}${item.lang ? ` (${escapeHtml(item.lang)})` : ''}</option>`).join('');
    const mate = others.find((item) => post.translation_group && Number(item.translation_group) === Number(post.translation_group));
    $('#cms-post-translation').value = mate ? String(mate.id) : '';
  };
  const renderShare = (post) => {
    const canShare = !!post.id && !(post.status === 'published' && !post.scheduled);
    $('#cms-share-field').hidden = !canShare;
    const url = post.share_url || '';
    $('#cms-share-toggle').textContent = url ? 'Turn the link off' : 'Share a link';
    $('#cms-share-url').hidden = !url;
    $('#cms-share-url').value = url ? new URL(url, window.location.origin).href : '';
  };
  $('#cms-share-toggle')?.addEventListener('click', async () => {
    const id = Number($('#cms-post-id').value || 0);
    if (!id) return;
    const turnOn = $('#cms-share-url').hidden;
    try {
      const data = await call('posts/share', { method: 'POST', body: JSON.stringify({ id, on: turnOn }) });
      current = data.post || current;
      renderShare(data.post || {});
      note(turnOn ? 'The draft is shared at the link below' : 'The draft link is off');
    } catch (error) {
      note(error.message || 'Could not change the link', true);
    }
  });
  $('#cms-share-url')?.addEventListener('focus', (event) => event.target.select());

  // API 9 routes answer with a real file download, so a plain link does the work.
  const exportAs = (format) => {
    const link = document.createElement('a');
    link.href = sneeze.url(`api/plugin/${sneeze.plugin.id}/posts/export?format=${format}`);
    link.download = '';
    document.body.appendChild(link);
    link.click();
    link.remove();
  };
  $('#cms-export-json')?.addEventListener('click', () => exportAs('json'));
  $('#cms-export-markdown')?.addEventListener('click', () => exportAs('markdown'));
  $('#cms-import-run')?.addEventListener('click', async () => {
    const files = Array.from($('#cms-import-file').files || []);
    if (!files.length) {
      note('Choose a file to import first', true);
      return;
    }
    const format = $('#cms-import-format').value;
    const payload = format === 'markdown'
      ? { format, documents: await Promise.all(files.map(async (file) => ({ name: file.name, text: await file.text() }))) }
      : { format, content: await files[0].text() };
    try {
      const data = await call('posts/import', { method: 'POST', body: JSON.stringify(payload) });
      $('#cms-import-file').value = '';
      await loadPosts();
      const extra = [data.skipped ? `${data.skipped} skipped` : '', data.redirects ? `${data.redirects} redirects` : '', ...(data.warnings || []).slice(0, 2)].filter(Boolean).join(', ');
      note(`Imported ${data.created} ${data.created === 1 ? 'post' : 'posts'}${extra ? ` (${extra})` : ''}`);
    } catch (error) {
      note(error.message || 'Import failed', true);
    }
  });

  // The first request after a plugin is enabled or updated can reach the server before its routes are
  // ready (a 404 "Not found"). Ask again a few times before giving up, and share the answer.
  let mePending = null;
  const loadMe = () => {
    if (!mePending) {
      const attempt = async (left) => {
        try {
          return await call('me');
        } catch (error) {
          if (left <= 0) throw error;
          await new Promise((resolve) => setTimeout(resolve, 700 * (5 - left)));
          return attempt(left - 1);
        }
      };
      mePending = attempt(4).catch((error) => {
        mePending = null;
        throw error;
      });
    }
    return mePending;
  };

  loadMe().catch(() => ({}))
    .then((info) => import(new URL(`cms-orphans.js?v=${encodeURIComponent(info?.build || Date.now())}`, import.meta.url).href))
    .then((module) => module.default({ root, call, note, loadPosts, confirm: askConfirm }))
    .catch(() => {});

  // ------------------------------------------------- duplicate, templates, snippets, calendar
  let snippets = [];
  const duplicatePost = async (id) => {
    const data = await call('posts/duplicate', { method: 'POST', body: JSON.stringify({ id }) });
    await loadPosts();
    note(`Made “${data.post?.title || 'a copy'}” as a draft`);
    return data.post;
  };

  const renderSnippets = () => {
    const pick = $('#cms-snippet-pick');
    const tpl = $('#cms-template-pick');
    const fill = (select, kind, first) => {
      if (!select) return;
      select.innerHTML = `<option value="">${first}</option>` + snippets.filter((item) => item.kind === kind)
        .map((item) => `<option value="${item.id}">${escapeHtml(item.name)}</option>`).join('');
      select.hidden = select.options.length < 2;
    };
    fill(pick, 'snippet', 'Insert snippet…');
    fill(tpl, 'template', 'Blank post');
  };
  const loadSnippets = async () => {
    try {
      snippets = (await call('posts/snippets')).snippets || [];
    } catch {
      snippets = [];
    }
    renderSnippets();
  };
  root.querySelector('#cms-snippet-menu')?.addEventListener('click', (event) => {
    if (event.target.closest('#cms-snippet-save, #cms-template-save') === null) return;
    setTimeout(() => { $('#cms-snippet-menu').open = false; }, 0);
  });
  $('#cms-snippet-pick')?.addEventListener('change', (event) => {
    const item = snippets.find((row) => String(row.id) === event.target.value);
    event.target.value = '';
    if (item) {
      body.insertHtml(item.html);
      changed();
    }
  });
  $('#cms-snippet-save')?.addEventListener('click', async () => {
    const name = $('#cms-snippet-name').value.trim();
    const html = body.selectionHtml() || '';
    if (!name || !html.trim()) {
      note('Select some text and type a name for the snippet', true);
      return;
    }
    try {
      snippets = (await call('posts/snippets', { method: 'POST', body: JSON.stringify({ name, kind: 'snippet', html }) })).snippets || [];
      $('#cms-snippet-name').value = '';
      renderSnippets();
      note(`Saved snippet “${name}”`);
    } catch (error) {
      note(error.message || 'Could not save the snippet', true);
    }
  });
  $('#cms-template-save')?.addEventListener('click', async () => {
    const name = $('#cms-snippet-name').value.trim();
    if (!name || !body.get().trim()) {
      note('Type a name, and write something to keep as a template', true);
      return;
    }
    try {
      snippets = (await call('posts/snippets', { method: 'POST', body: JSON.stringify({ name, kind: 'template', html: body.get() }) })).snippets || [];
      $('#cms-snippet-name').value = '';
      renderSnippets();
      note(`Saved the text as the post template “${name}”`);
    } catch (error) {
      note(error.message || 'Could not save the template', true);
    }
  });
  $('#cms-duplicate-post')?.addEventListener('click', async () => {
    const id = Number($('#cms-post-id').value || 0);
    if (!id) return;
    if (dirty) await save(false);
    try {
      const copy = await duplicatePost(id);
      if (copy?.id) await openEditor(copy.id);
    } catch (error) {
      note(error.message || 'Could not duplicate the post', true);
    }
  });

  // Calendar: drafts and scheduled posts can be dragged to another day.
  let calendarMonth = new Date();
  calendarMonth.setDate(1);
  const dayKey = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  const renderCalendar = () => {
    const host = $('#cms-calendar-grid');
    if (!host) return;
    const year = calendarMonth.getFullYear();
    const month = calendarMonth.getMonth();
    $('#cms-calendar-title').textContent = calendarMonth.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
    const first = new Date(year, month, 1);
    const offset = (first.getDay() + 6) % 7; // Monday first
    const days = new Date(year, month + 1, 0).getDate();
    const byDay = {};
    posts.forEach((post) => {
      const stamp = String(post.published_at || '').slice(0, 10);
      if (stamp) (byDay[stamp] = byDay[stamp] || []).push(post);
    });
    let html = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((name) => `<div class="cms-cal__head">${name}</div>`).join('');
    for (let i = 0; i < offset; i += 1) html += '<div class="cms-cal__cell is-empty"></div>';
    for (let day = 1; day <= days; day += 1) {
      const key = dayKey(new Date(year, month, day));
      const items = (byDay[key] || []).map((post) => {
        const movable = !isLive(post);
        return `<button type="button" class="cms-cal__post cms-status--${isScheduled(post) ? 'scheduled' : post.status}" data-cal-open="${post.id}"${movable ? ` draggable="true" data-cal-drag="${post.id}"` : ''} title="${escapeHtml(statusLabel(post))}">${escapeHtml(post.title || '(no title)')}</button>`;
      }).join('');
      html += `<div class="cms-cal__cell${key === dayKey(new Date()) ? ' is-today' : ''}" data-cal-day="${key}" tabindex="0" aria-label="${key}. Press Enter to start a draft on this day."><span class="cms-cal__num">${day}</span>${items}</div>`;
    }
    host.innerHTML = html;
  };
  const showCalendar = (on) => {
    $('#cms-calendar').hidden = !on;
    $('.cms-table-wrap', root).hidden = on;
    $('#cms-toggle-calendar').textContent = on ? 'List' : 'Calendar';
    if (on) renderCalendar();
  };
  $('#cms-toggle-calendar')?.addEventListener('click', () => showCalendar($('#cms-calendar').hidden));
  $('#cms-calendar-prev')?.addEventListener('click', () => { calendarMonth.setMonth(calendarMonth.getMonth() - 1); renderCalendar(); });
  $('#cms-calendar-next')?.addEventListener('click', () => { calendarMonth.setMonth(calendarMonth.getMonth() + 1); renderCalendar(); });
  $('#cms-calendar-today')?.addEventListener('click', () => {
    calendarMonth = new Date();
    calendarMonth.setDate(1);
    renderCalendar();
  });
  $('#cms-calendar-grid')?.addEventListener('click', async (event) => {
    const open = event.target.closest('[data-cal-open]');
    if (open) {
      openEditor(Number(open.dataset.calOpen));
      return;
    }
    // A click on an empty part of a day starts a draft dated to that day.
    const cell = event.target.closest('[data-cal-day]');
    if (!cell) return;
    await openEditor(0);
    const [y, m, d] = cell.dataset.calDay.split('-');
    $('#cms-post-published-at').value = `${y}-${m}-${d}T09:00`;
    $('#cms-post-published-at').dispatchEvent(new Event('change', { bubbles: true }));
  });
  // Keyboard alternative to dragging: Shift with the arrow keys moves a focused draft or scheduled post.
  $('#cms-calendar-grid')?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && event.target.matches('[data-cal-day]')) event.target.click();
  });
  $('#cms-calendar-grid')?.addEventListener('keydown', async (event) => {
    const button = event.target.closest('[data-cal-drag]');
    const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
    if (!button || !event.shiftKey || !step) return;
    event.preventDefault();
    const id = Number(button.dataset.calDrag);
    const post = posts.find((item) => Number(item.id) === id);
    const from = new Date(`${String(post?.published_at || '').slice(0, 10)}T12:00:00`);
    if (!post || Number.isNaN(from.getTime())) return;
    from.setDate(from.getDate() + step);
    try {
      await call('posts/reschedule', { method: 'POST', body: JSON.stringify({ id, date: dayKey(from) }) });
      await loadPosts();
      renderCalendar();
      $(`#cms-calendar-grid [data-cal-drag="${id}"]`)?.focus();
      note(`Moved to ${dayKey(from)}`);
    } catch (error) {
      note(error.message || 'Could not move the post', true);
    }
  });
  $('#cms-calendar-grid')?.addEventListener('dragstart', (event) => {
    const drag = event.target.closest('[data-cal-drag]');
    if (drag) event.dataTransfer.setData('text/plain', drag.dataset.calDrag);
  });
  $('#cms-calendar-grid')?.addEventListener('dragover', (event) => {
    if (event.target.closest('[data-cal-day]')) event.preventDefault();
  });
  $('#cms-calendar-grid')?.addEventListener('drop', async (event) => {
    const cell = event.target.closest('[data-cal-day]');
    const id = Number(event.dataTransfer.getData('text/plain'));
    if (!cell || !id) return;
    event.preventDefault();
    try {
      await call('posts/reschedule', { method: 'POST', body: JSON.stringify({ id, date: cell.dataset.calDay }) });
      await loadPosts();
      renderCalendar();
      note(`Moved to ${cell.dataset.calDay}`);
    } catch (error) {
      note(error.message || 'Could not move the post', true);
    }
  });

  // Writing helpers: counts, readability, SEO checklist, alt text, link check.
  let checkTimer = 0;
  let trashing = false;
  const badge = $('#cms-check-badge');
  const showBadge = (report) => {
    if (!badge) return;
    const issues = report.seo.checks.filter((item) => !item.ok).length + report.missing_alt.length
      + (report.link_results || []).filter((item) => !item.ok).length;
    badge.hidden = false;
    badge.textContent = issues ? `⚠ ${issues} to fix` : '✓ Checks pass';
    badge.classList.toggle('is-bad', issues > 0);
  };
  badge?.addEventListener('click', () => {
    const box = $('#cms-helpers-box');
    if (!box) return;
    box.open = true;
    box.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' });
  });
  const runCheck = async (links = false, quiet = false) => {
    const out = $('#cms-check-out');
    if (!quiet) out.textContent = 'Checking…';
    try {
      const payload = formPayload();
      const report = await call('posts/check', { method: 'POST', body: JSON.stringify({ ...payload, check_links: links }) });
      const rows = report.seo.checks.map((item) => `<li class="${item.ok ? 'is-ok' : 'is-bad'}">${item.ok ? '✓' : '✗'} ${escapeHtml(item.message)}</li>`).join('');
      const alt = report.missing_alt.length ? `<p>Add alt text: ${report.missing_alt.map((item) => `<code>${escapeHtml(item.src)}</code>`).join(', ')}</p>` : '';
      const linkRows = (report.link_results || []).map((item) => `<li class="${item.ok ? 'is-ok' : 'is-bad'}">${item.ok ? '✓' : '✗'} ${escapeHtml(item.url)} ${item.status ? `(${item.status})` : escapeHtml(item.note || '')}</li>`).join('');
      out.innerHTML = `<p><strong>${report.words}</strong> words · ${report.reading_minutes} min read · readability ${report.readability.score} (${escapeHtml(report.readability.label)})</p>`
        + `<p>SEO: ${report.seo.passed} of ${report.seo.total}</p><ul class="cms-checklist">${rows}</ul>${alt}`
        + (linkRows ? `<p>Links</p><ul class="cms-checklist">${linkRows}</ul>` : '');
      showBadge(report);
    } catch (error) {
      if (!quiet) out.textContent = error.message || 'The check did not run';
    }
  };
  $('#cms-run-check')?.addEventListener('click', () => runCheck(false));
  $('#cms-check-links')?.addEventListener('click', () => runCheck(true));

  // ---------------------------------------------------------------- post editor

  const form = $('#cms-post-form');
  const listView = $('#cms-list-view');
  const tabs = $('#cms-tabs');
  const titleInput = $('#cms-post-title');
  const saved = $('#cms-editor-saved');
  let current = null; // the post as last loaded or saved
  let baseline = '';
  let dirty = false;
  let autosaveTimer = 0;

  // Unsaved edits are kept in this browser, per post, until the post is saved.
  const draftKey = (id) => `tissue-cms:draft:${window.location.host}:${sneeze.plugin.id}:${id || 'new'}`;
  function localDraft(id) {
    try {
      const raw = window.localStorage.getItem(draftKey(id));
      return raw ? JSON.parse(raw) : null;
    } catch {
      return null;
    }
  }
  const storeDraft = (id, value) => {
    try {
      if (value) window.localStorage.setItem(draftKey(id), JSON.stringify(value));
      else window.localStorage.removeItem(draftKey(id));
    } catch {
      // Private windows and full storage: autosave is a convenience, saving still works.
    }
  };

  const formPayload = () => {
    const id = $('#cms-post-id').value;
    const payload = {
      title: titleInput.value.replace(/\s*\n\s*/g, ' ').trim(),
      slug: $('#cms-post-slug').value,
      status: $('#cms-post-status').value,
      body_html: body.get(),
      excerpt: $('#cms-post-excerpt').value,
      featured_image: $('#cms-post-featured').value,
      author_name: $('#cms-post-author-name').value,
      author_url: $('#cms-post-author-url').value,
      categories: $('#cms-post-categories').value,
      tags: $('#cms-post-tags').value,
      series: $('#cms-post-series').value,
      pinned: $('#cms-post-pinned').checked,
      audio_url: $('#cms-post-audio').value,
      audio_duration: $('#cms-post-duration').value,
      episode: Number($('#cms-post-episode').value || 0),
      coauthors: $('#cms-post-coauthors').value,
      lang: $('#cms-post-lang').value,
      translation_of: Number($('#cms-post-translation').value || 0),
      priority: $('#cms-post-priority').value,
      password: $('#cms-post-password').value,
      post_type: $('#cms-post-type').value,
      link_url: $('#cms-post-link').value,
      published_at: $('#cms-post-published-at').value || null,
      seo_title: $('#cms-post-seo-title').value,
      seo_description: $('#cms-post-seo-description').value,
      og_image: $('#cms-post-og-image').value,
      canonical_url: $('#cms-post-canonical').value,
      robots: $('#cms-post-robots').value,
    };
    if (id) payload.id = Number(id);
    return payload;
  };
  const snapshot = () => JSON.stringify(formPayload());

  // Fields left empty fill themselves in from the post; typing a value overrides them.
  // autoExcerpt and firstImage mirror CmsPublish::autoExcerpt and ::firstImage.
  const autoExcerpt = (html) => {
    const doc = new DOMParser().parseFromString(`<div>${html || ''}</div>`, 'text/html');
    doc.querySelectorAll('script,style').forEach((el) => el.remove());
    const text = (doc.body.textContent || '').replace(/\s+/g, ' ').trim();
    if (text.length <= 160) return text;
    const cut = text.slice(0, 160);
    const space = cut.lastIndexOf(' ');
    return `${(space > 80 ? cut.slice(0, space) : cut).replace(/[ ,.;:!?-]+$/, '')}…`;
  };
  const firstImage = (html) => {
    const doc = new DOMParser().parseFromString(`<div>${html || ''}</div>`, 'text/html');
    for (const img of doc.querySelectorAll('img[src]')) {
      const src = (img.getAttribute('src') || '').trim();
      if (src && !/^data:/i.test(src)) return src;
    }
    return '';
  };

  const fillPost = (post) => {
    $('#cms-post-id').value = post.id || '';
    titleInput.value = post.title || '';
    $('#cms-post-slug').value = post.slug || '';
    $('#cms-post-status').value = post.status || 'draft';
    body.set(post.body_editor ?? post.body_html ?? '');
    const bodyHtml = post.body_html ?? '';
    $('#cms-post-excerpt').value = post.excerpt && post.excerpt !== autoExcerpt(bodyHtml) ? post.excerpt : '';
    $('#cms-post-featured').value = post.featured_image && post.featured_image !== firstImage(bodyHtml) ? post.featured_image : '';
    $('#cms-post-author-name').value = post.author_name || '';
    $('#cms-post-author-url').value = post.author_url || '';
    $('#cms-post-categories').value = (post.categories || []).join(', ');
    $('#cms-post-tags').value = (post.tags || []).join(', ');
    $('#cms-post-series').value = post.series || '';
    $('#cms-post-pinned').checked = !!post.pinned;
    $('#cms-post-audio').value = post.audio_url || '';
    $('#cms-podcast-box').hidden = !(me.podcast || post.audio_url);
    $('#cms-post-duration').value = post.audio_duration || '';
    $('#cms-post-episode').value = post.episode || '';
    $('#cms-post-coauthors').value = (post.coauthors || []).join(', ');
    $('#cms-post-priority').value = post.priority || '';
    $('#cms-post-password').value = post.password || '';
    fillLanguages(post);
    renderShare(post);
    $('#cms-post-type').value = post.post_type || 'article';
    $('#cms-post-link').value = post.link_url || '';
    $('#cms-post-published-at').value = toLocalInput(post.published_at);
    $('#cms-post-seo-title').value = post.seo_title && post.seo_title !== post.title ? post.seo_title : '';
    $('#cms-post-seo-description').value = post.seo_description && post.seo_description !== post.excerpt ? post.seo_description : '';
    $('#cms-post-og-image').value = post.og_image && post.og_image !== post.featured_image ? post.og_image : '';
    $('#cms-post-canonical').value = post.canonical_url || '';
    $('#cms-post-robots').value = post.robots || 'index,follow';
    setFeaturedPreview(post.featured_preview || '');
    refreshSide();
  };

  const setBaseline = () => {
    baseline = snapshot();
    dirty = false;
    renderSaved();
  };

  function renderSaved() {
    if (!saved) return;
    if (dirty) {
      saved.textContent = 'Unsaved changes, kept in this browser';
    } else if (current?.updated_at) {
      saved.textContent = `Saved ${formatWhen(current.updated_at)}${current.updated_by ? ` by ${current.updated_by}` : ''}`;
    } else {
      saved.textContent = 'Not saved yet';
    }
    saved.classList.toggle('is-dirty', dirty);
  }

  const autosave = () => {
    clearTimeout(autosaveTimer);
    const id = Number($('#cms-post-id').value || 0);
    const now = snapshot();
    dirty = now !== baseline;
    storeDraft(id, dirty ? { payload: JSON.parse(now), at: new Date().toISOString(), base: current?.updated_at || null } : null);
    renderSaved();
  };
  const changed = () => {
    if (form.hidden) return;
    refreshSide();
    clearTimeout(autosaveTimer);
    autosaveTimer = setTimeout(autosave, 800);
    clearTimeout(checkTimer);
    checkTimer = setTimeout(() => runCheck(false, true), 3000);
    scheduleSplit();
  };
  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  window.addEventListener('beforeunload', (event) => {
    if (form.hidden) return;
    autosave();
    if (dirty) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  const showDraftBanner = (draft) => {
    const banner = $('#cms-draft-banner');
    if (!draft) {
      banner.hidden = true;
      return;
    }
    const newer = current?.updated_at && draft.base && draft.base !== current.updated_at;
    $('#cms-draft-text').textContent = `This browser has edits from ${formatWhen(draft.at)} that were not saved.`
      + (newer ? ' The post was saved again since then, so restoring them replaces that version in the editor.' : '');
    banner.hidden = false;
    banner.dataset.draft = JSON.stringify(draft.payload);
  };

  $('#cms-draft-restore')?.addEventListener('click', () => {
    const banner = $('#cms-draft-banner');
    let payload = null;
    try {
      payload = JSON.parse(banner.dataset.draft || 'null');
    } catch {
      payload = null;
    }
    banner.hidden = true;
    if (!payload) return;
    fillPost({
      ...current,
      ...payload,
      id: current?.id || '',
      body_editor: payload.body_html,
      categories: splitList(payload.categories),
      tags: splitList(payload.tags),
      featured_preview: payload.featured_image === current?.featured_image ? current?.featured_preview : '',
    });
    autosave();
    note('Unsaved edits restored. Save to keep them.');
  });
  $('#cms-draft-discard')?.addEventListener('click', () => {
    $('#cms-draft-banner').hidden = true;
    storeDraft(Number($('#cms-post-id').value || 0), null);
  });

  // The editor is a page of its own: the list and the tabs step aside.
  const showEditor = (on) => {
    form.hidden = !on;
    listView.hidden = on;
    if (tabs) tabs.hidden = on;
    root.classList.toggle('cms-is-editing', on);
    try {
      const url = new URL(window.location.href);
      url.hash = on ? (current?.id ? `post-${current.id}` : 'new-post') : '';
      window.history.replaceState(window.history.state, '', url.href.replace(/#$/, ''));
    } catch {
      // The address is a convenience.
    }
  };

  const openEditor = async (id) => {
    if (!form.hidden && dirty) autosave();
    let post = { status: 'draft', robots: 'index,follow', categories: [], tags: [], author_name: me.username || '' };
    if (id) {
      try {
        post = (await call(`posts?id=${encodeURIComponent(id)}`)).post || post;
      } catch (error) {
        note(error.message || 'Could not open the post', true);
        return;
      }
    }
    current = id ? post : null;
    showTab('posts');
    showEditor(true);
    fillPost(post);
    setBaseline();
    showDraftBanner(localDraft(id || 0));
    loadRevisions();
    if (badge) badge.hidden = true;
    if (id) runCheck(false, true);
    if (splitOn) renderSplit();
    window.scrollTo?.({ top: 0 });
    if (!id) {
      const template = snippets.find((row) => String($('#cms-template-pick')?.value || '') === String(row.id));
      if (template) {
        body.set(template.html);
        changed();
      }
      titleInput.focus();
    }
    autoGrow();
  };

  const closeEditor = async () => {
    const leftId = Number($('#cms-post-id').value || 0);
    const leftDirty = dirty;
    if (dirty) autosave();
    clearTimeout(autosaveTimer);
    clearTimeout(checkTimer);
    if (leftDirty && !trashing) {
      toast('Your edits are kept in this browser, but they are not saved to the site yet.', () => openEditor(leftId), 'Reopen');
    }
    current = null;
    if (splitOn) setSplit(false);
    showEditor(false);
    await loadPosts().catch((error) => note(error.message || 'Could not load posts', true));
    loadSnippets();
  };

  $('#cms-new-post')?.addEventListener('click', () => openEditor(0));
  $('#cms-editor-back')?.addEventListener('click', closeEditor);

  // Posts opened from elsewhere in the studio (Simple mode opens a post page at #post-ID).
  window.addEventListener('hashchange', () => {
    const match = window.location.hash.match(/^#(?:post-(\d+)|new-post)$/);
    if (!match) return;
    const id = match[1] ? Number(match[1]) : 0;
    if (form.hidden || Number($('#cms-post-id').value || 0) !== id) openEditor(id);
  });

  // The Post side tab in the canvas asks for the full post editor.
  window.addEventListener('cms:open-post', (event) => openEditor(Number(event.detail || 0)));

  // The studio opens a post in this workspace (Simple mode) and says which one.
  if (sneeze.studio && typeof sneeze.studio.on === 'function') {
    sneeze.studio.on('route', (route) => {
      if (!route || route.page_kind !== 'cms.post' || !route.page_id) return;
      if (form.hidden || Number($('#cms-post-id').value || 0) !== Number(route.page_id)) openEditor(Number(route.page_id));
    });
  }

  // The settings sidebar starts closed so writing is just title and text; the choice is remembered.
  const sideToggle = $('#cms-toggle-side');
  const sideBox = $('#cms-editor-side');
  const layoutBox = form.querySelector('.cms-editor__layout');
  const setSide = (open) => {
    if (!sideBox || !layoutBox) return;
    sideBox.hidden = !open;
    layoutBox.classList.toggle('no-side', !open);
    sideToggle?.setAttribute('aria-pressed', open ? 'true' : 'false');
    try { localStorage.setItem('cms.sidebar', open ? '1' : '0'); } catch { /* private mode */ }
  };
  let sideOpen = false;
  try { sideOpen = localStorage.getItem('cms.sidebar') === '1'; } catch { /* private mode */ }
  setSide(sideOpen);
  sideToggle?.addEventListener('click', () => setSide(sideBox.hidden));

  // Date shortcuts next to the publish date.
  form.querySelector('.cms-presets')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-preset]');
    if (!button) return;
    const at = new Date();
    if (button.dataset.preset === 'clear') {
      $('#cms-post-published-at').value = '';
    } else {
      if (button.dataset.preset === 'tomorrow') {
        at.setDate(at.getDate() + 1);
        at.setHours(8, 0, 0, 0);
      } else if (button.dataset.preset === 'monday') {
        at.setDate(at.getDate() + ((8 - at.getDay()) % 7 || 7));
        at.setHours(8, 0, 0, 0);
      }
      const pad = (n) => String(n).padStart(2, '0');
      $('#cms-post-published-at').value = `${at.getFullYear()}-${pad(at.getMonth() + 1)}-${pad(at.getDate())}T${pad(at.getHours())}:${pad(at.getMinutes())}`;
    }
    $('#cms-post-published-at').dispatchEvent(new Event('input', { bubbles: true }));
  });

  // Tags and categories already used on other posts, one click away.
  const tagBox = $('#cms-tag-suggest');
  const suggestTerms = () => {
    if (!tagBox) return;
    const have = new Set($('#cms-post-tags').value.split(',').map((t) => t.trim().toLowerCase()).filter(Boolean));
    const counts = new Map();
    posts.forEach((post) => (post.tags || []).forEach((tag) => {
      if (!have.has(String(tag).toLowerCase())) counts.set(tag, (counts.get(tag) || 0) + 1);
    }));
    const top = Array.from(counts.entries()).sort((a, b) => b[1] - a[1]).slice(0, 6).map(([tag]) => tag);
    tagBox.hidden = !top.length;
    tagBox.innerHTML = top.length ? `Used before: ${top.map((tag) => `<button type="button" class="btn btn--ghost btn--sm" data-add-tag="${escapeHtml(tag)}">${escapeHtml(tag)}</button>`).join(' ')}` : '';
    const cats = new Map();
    posts.forEach((post) => (post.categories || []).forEach((cat) => cats.set(cat, (cats.get(cat) || 0) + 1)));
    const topCat = Array.from(cats.entries()).sort((a, b) => b[1] - a[1])[0];
    $('#cms-post-categories').placeholder = topCat ? `Most used: ${topCat[0]}` : 'news, product';
  };
  tagBox?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-add-tag]');
    if (!button) return;
    const field = $('#cms-post-tags');
    field.value = field.value.trim().replace(/,\s*$/, '');
    field.value = field.value ? `${field.value}, ${button.dataset.addTag}` : button.dataset.addTag;
    field.dispatchEvent(new Event('input', { bubbles: true }));
    suggestTerms();
  });
  $('#cms-post-tags')?.addEventListener('input', suggestTerms);
  window.addEventListener('cms:open-post', () => setTimeout(suggestTerms, 0));
  setTimeout(suggestTerms, 500);

  // Focus mode: the studio hides its sidebar, top bar and panels around the editor.
  const focusButton = $('#cms-focus-post');
  const setFocus = (on) => {
    if (sneeze.studio && typeof sneeze.studio.setFocusMode === 'function') sneeze.studio.setFocusMode(on);
  };
  if (focusButton) {
    focusButton.hidden = !(sneeze.studio && typeof sneeze.studio.setFocusMode === 'function');
    focusButton.addEventListener('click', () => setFocus(!sneeze.studio.isFocusMode()));
    if (sneeze.studio && typeof sneeze.studio.on === 'function') {
      sneeze.studio.on('focus', (on) => {
        focusButton.textContent = on ? 'Leave focus' : 'Focus';
        root.classList.toggle('is-focus', Boolean(on));
      });
    }
  }

  // Command palette entries with their own shortcuts (Ctrl/Cmd+K lists them, "?" shows the keys).
  if (sneeze.studio && typeof sneeze.studio.registerCommand === 'function') {
    const command = (cmd) => {
      try {
        sneeze.studio.registerCommand(cmd);
      } catch {
        // An older studio, or the shortcut is taken: the buttons still work.
      }
    };
    const inWorkspace = () => {
      if (sneeze.studio.openWorkspace) sneeze.studio.openWorkspace(`plugin-${sneeze.plugin.id}-cms`);
    };
    command({ id: 'cms-new-post', label: 'New post', keywords: ['write', 'blog', 'cms'], shortcut: 'mod+alt+n', bind: true, run: () => { inWorkspace(); openEditor(0); } });
    command({ id: 'cms-publish-post', label: 'Publish this post', keywords: ['cms'], shortcut: 'mod+alt+p', bind: true, run: () => { if (!form.hidden) publish(); } });
    command({ id: 'cms-focus', label: 'Focus mode for the post editor', keywords: ['distraction free', 'zen', 'cms'], shortcut: 'mod+alt+f', bind: true, run: () => { if (!form.hidden) setFocus(!sneeze.studio.isFocusMode()); } });
    command({ id: 'cms-posts', label: 'All posts', keywords: ['cms', 'blog'], run: () => { inWorkspace(); closeEditor(); } });
  }

  const save = async (publish) => {
    const payload = formPayload();
    if (!payload.title) {
      note('Give the post a title first', true);
      titleInput.focus();
      return;
    }
    if (publish) payload.status = 'published';
    const wasNew = !payload.id;
    try {
      const data = await call('posts', { method: 'POST', body: JSON.stringify(payload) });
      storeDraft(wasNew ? 0 : payload.id, null);
      current = data.post;
      let message = data.post.scheduled ? `Saved and scheduled for ${formatWhen(data.post.published_at)}` : 'Post saved';
      if (publish && !data.post.scheduled) {
        const published = await call('posts/publish', { method: 'POST', body: '{}' });
        current = (await call(`posts?id=${encodeURIComponent(data.post.id)}`)).post || current;
        message = `Saved and published${published.pages_republished ? `, with ${published.pages_republished} pages that list posts` : ''}`;
      }
      fillPost(current);
      setBaseline();
      $('#cms-draft-banner').hidden = true;
      if (wasNew) showEditor(true);
      loadRevisions();
      loadPosts().catch(() => {});
      note(message);
    } catch (error) {
      note(error.message || 'Save failed', true);
    }
  };

  // Things worth a second look before the post goes live. Nothing blocks: the writer can publish anyway.
  const readyIssues = (payload) => {
    const issues = [];
    const doc = new DOMParser().parseFromString(`<div>${payload.body_html || ''}</div>`, 'text/html');
    const noAlt = Array.from(doc.querySelectorAll('img')).filter((img) => !(img.getAttribute('alt') || '').trim()).length;
    if (!doc.body.textContent.trim() && !doc.querySelector('img,iframe,video')) issues.push('The post has no text.');
    if (noAlt) issues.push(`${noAlt} ${noAlt === 1 ? 'image has' : 'images have'} no alt text.`);
    if (!String(payload.categories || '').trim() && !String(payload.tags || '').trim()) issues.push('No category or tag.');
    if ((payload.seo_title || '').length > 60) issues.push('The SEO title is over 60 characters.');
    if ((payload.seo_description || '').length > 160) issues.push('The meta description is over 160 characters.');
    return issues;
  };
  const publish = async () => {
    const payload = formPayload();
    if (!payload.title) return save(true);
    const issues = readyIssues(payload);
    if (issues.length && !(await askConfirm(`Before publishing:\n\n• ${issues.join('\n• ')}`, 'Publish anyway'))) return undefined;
    return save(true);
  };

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    save(false);
  });
  $('#cms-save-publish')?.addEventListener('click', () => publish());
  form.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      save(false);
    } else if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
      event.preventDefault();
      publish();
    }
  });

  $('#cms-delete-post')?.addEventListener('click', async () => {
    const id = $('#cms-post-id').value;
    if (!id) {
      storeDraft(0, null);
      await closeEditor();
      return;
    }
    try {
      await trashWithUndo(Number(id), async () => {
        dirty = false;
        trashing = true;
        try {
          await closeEditor();
        } finally {
          trashing = false;
        }
      });
    } catch (error) {
      note(error.message || 'Could not move it to the trash', true);
    }
  });

  // The title grows with its text, like a heading.
  function autoGrow() {
    titleInput.style.height = 'auto';
    titleInput.style.height = `${titleInput.scrollHeight}px`;
  }
  titleInput.addEventListener('input', autoGrow);
  titleInput.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      body.focus?.();
    }
  });

  // The slug can be typed right under the title; it is the same value as the Slug field in the sidebar.
  $('#cms-address-slug')?.addEventListener('input', (event) => {
    $('#cms-post-slug').value = event.target.value;
  });

  // The sidebar notes that follow the form: status, address, schedule, series, SEO snippet.
  const postsBase = () => String(me.posts_url || '/posts.html').replace(/posts\.html$/, '');
  function refreshSide() {
    const payload = formPayload();
    const id = Number(payload.id || 0);
    const when = payload.published_at ? new Date(payload.published_at) : null;
    const future = when && !Number.isNaN(when.getTime()) && when.getTime() > Date.now();
    const state = $('#cms-editor-state');
    const live = payload.status === 'published' && !future;
    state.textContent = payload.status === 'published' ? (future ? 'Scheduled' : 'Published') : 'Draft';
    state.className = `cms-pill cms-pill--${payload.status === 'published' ? (future ? 'scheduled' : 'published') : 'draft'}`;
    $('#cms-save-publish').textContent = live && current?.status === 'published' ? 'Update' : (future ? 'Schedule' : 'Publish');

    const scheduleNote = $('#cms-post-schedule-note');
    if (future) {
      scheduleNote.textContent = payload.status === 'published'
        ? `Scheduled. The post goes live at ${formatWhen(payload.published_at)} if a cron job runs Sneeze, otherwise the next time someone uses the studio after that.`
        : 'This date is in the future. Publish to schedule the post.';
    } else {
      scheduleNote.textContent = 'Leave empty to use the time you publish. Pick a future time to schedule the post.';
    }

    const address = $('#cms-post-address');
    const file = current?.file;
    const fixed = address.querySelector('[data-addr-fixed]');
    const fresh = address.querySelector('[data-addr-new]');
    const slugBox = $('#cms-address-slug');
    if (file && current?.address) {
      fixed.hidden = false;
      fresh.hidden = true;
      const link = address.querySelector('[data-addr-link]');
      link.href = current.address;
      link.textContent = current.address;
    } else {
      fixed.hidden = true;
      fresh.hidden = false;
      const stamp = (payload.published_at || new Date().toISOString()).slice(0, 16).replace('T', '-').replace(/:/g, '');
      address.querySelector('[data-addr-prefix]').textContent = `${postsBase()}posts/`;
      address.querySelector('[data-addr-suffix]').textContent = `-${stamp}.html`;
      slugBox.placeholder = slugify(payload.title) || 'title';
      if (document.activeElement !== slugBox) slugBox.value = $('#cms-post-slug').value;
    }

    const seriesNote = $('#cms-series-note');
    const series = payload.series.trim();
    if (series) {
      const key = slugify(series);
      const parts = posts.filter((post) => isLive(post) && Number(post.id) !== id && slugify(post.series || '') === key);
      const mine = { id, published_at: payload.published_at || new Date().toISOString().replace('T', ' ') };
      const ordered = [...parts, mine].sort((a, b) => String(a.published_at || '').localeCompare(String(b.published_at || '').replace('T', ' ')));
      const n = ordered.indexOf(mine) + 1;
      seriesNote.textContent = parts.length
        ? `${live ? 'This is' : 'Once published, this will be'} part ${n} of ${ordered.length} in “${series}”, ordered by publish date.`
        : `The first post in “${series}”. Give other posts the same series name to link them.`;
    } else {
      seriesNote.textContent = 'Posts with the same series name get “Part 1 of 3” and links between the parts, oldest first.';
    }

    $('#cms-clear-featured').hidden = !payload.featured_image;
    const autoEx = autoExcerpt(payload.body_html);
    const autoImg = firstImage(payload.body_html);
    const effExcerpt = payload.excerpt || autoEx;
    const effImage = payload.featured_image || autoImg;
    $('#cms-post-excerpt').placeholder = autoEx || 'Filled in from the text when left empty';
    $('#cms-post-featured').placeholder = autoImg || 'Uses the first image in the text when left empty';
    $('#cms-post-seo-title').placeholder = payload.title || 'Defaults to the title';
    $('#cms-post-seo-description').placeholder = effExcerpt || 'Defaults to the excerpt';
    $('#cms-post-og-image').placeholder = effImage || 'Defaults to the featured image';
    $('#cms-snippet-title').textContent = payload.seo_title || payload.title || 'Title';
    $('#cms-snippet-url').textContent = current?.address || `${postsBase()}posts/…`;
    $('#cms-snippet-desc').textContent = payload.seo_description || effExcerpt || 'Add an excerpt or a meta description to choose what search engines show here.';
    root.querySelectorAll('[data-cms-count]').forEach((el) => {
      const field = $(`#${el.dataset.cmsCount}`);
      const length = (field?.value || '').length;
      const max = Number(el.dataset.max || 0);
      el.textContent = length ? `${length}/${max}` : '';
      el.classList.toggle('is-over', length > max);
    });
    const text = htmlText(payload.body_html);
    const words = text ? text.split(/\s+/).filter(Boolean).length : 0;
    $('#cms-word-count').textContent = words ? `${words} ${words === 1 ? 'word' : 'words'} · ${Math.max(1, Math.round(words / 220))} min read` : '';
    refreshSummaries(payload, future);
  }

  // Each sidebar section keeps its open state in this browser and says what is inside while it is closed.
  const SIDE_KEY = 'tissue.cms.side';
  const sideKey = (box) => (box.querySelector('summary')?.firstChild?.textContent || '').trim();
  const sideState = () => {
    try {
      return JSON.parse(window.localStorage.getItem(SIDE_KEY) || '{}') || {};
    } catch (error) {
      return {};
    }
  };
  const sideBoxes = [...root.querySelectorAll('.cms-side')];
  const savedSides = sideState();
  sideBoxes.forEach((box) => {
    const name = sideKey(box);
    if (name && typeof savedSides[name] === 'boolean') box.open = savedSides[name];
    const summary = box.querySelector('summary');
    const hint = document.createElement('span');
    hint.className = 'cms-side__sum muted';
    summary.appendChild(hint);
    box.addEventListener('toggle', () => {
      const state = sideState();
      state[name] = box.open;
      try {
        window.localStorage.setItem(SIDE_KEY, JSON.stringify(state));
      } catch (error) {
        // Private mode: the sections just reset next time.
      }
    });
  });
  function refreshSummaries(payload, future) {
    const val = (id) => String($(`#${id}`)?.value || '').trim();
    const count = (id) => val(id).split(',').map((item) => item.trim()).filter(Boolean).length;
    const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
    const seoIssues = [!val('cms-post-seo-description') && !val('cms-post-excerpt'), val('cms-post-seo-title').length > 60, val('cms-post-seo-description').length > 160].filter(Boolean).length;
    const sums = {
      Publishing: `${payload.status === 'published' ? (future ? 'Scheduled' : 'Published') : 'Draft'}${payload.published_at ? ` · ${formatDay(payload.published_at)}` : ''}${payload.pinned ? ' · pinned' : ''}`,
      'Post type': $('#cms-post-type')?.selectedOptions[0]?.textContent.split(' (')[0] || '',
      'Categories, tags and series': [count('cms-post-categories') && plural(count('cms-post-categories'), 'category', 'categories'), count('cms-post-tags') && plural(count('cms-post-tags'), 'tag', 'tags'), val('cms-post-series')].filter(Boolean).join(' · '),
      'Featured image': val('cms-post-featured') ? 'Set' : '',
      Excerpt: val('cms-post-excerpt') ? 'Set' : '',
      Author: val('cms-post-author-name'),
      'SEO and social': seoIssues ? plural(seoIssues, 'warning', 'warnings') : (val('cms-post-seo-title') || val('cms-post-seo-description') ? 'OK' : ''),
    };
    sideBoxes.forEach((box) => {
      const hint = box.querySelector('.cms-side__sum');
      if (hint) hint.textContent = sums[sideKey(box)] ? sums[sideKey(box)] : '';
    });
  }

  // ------------------------------------------------- history, comments, review
  // A post is a Sneeze page, so these are the studio's own panels for that page.

  function loadRevisions() {
    const id = Number($('#cms-post-id').value || 0);
    $('#cms-revisions-box').hidden = !id;
  }
  const studioPanel = (name) => () => {
    const id = Number($('#cms-post-id').value || 0);
    const open = sneeze.studio && sneeze.studio[name];
    if (!id || typeof open !== 'function') return;
    open(id);
  };
  $('#cms-open-history')?.addEventListener('click', studioPanel('openHistory'));
  $('#cms-open-comments')?.addEventListener('click', studioPanel('openComments'));
  $('#cms-open-review')?.addEventListener('click', studioPanel('openReview'));

  // ---------------------------------------------------------------- sources

  const renderSources = () => {
    const list = $('#cms-source-list');
    if (!list) return;
    list.innerHTML = '';
    sources.forEach((source) => {
      const li = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'event';
      const subtitle = source.adapter === 'builtin_posts'
        ? 'Built-in posts'
        : (source.config?.url || source.adapter || '');
      button.innerHTML = `<div class="event__details"><h3>${escapeHtml(source.name)}</h3><p>${escapeHtml(subtitle)}</p></div>`;
      button.addEventListener('click', () => selectSource(source));
      li.appendChild(button);
      list.appendChild(li);
    });
  };

  const showRemoteFields = (builtin) => {
    const remote = $('#cms-source-remote');
    const remove = $('#cms-source-delete');
    if (remote) remote.hidden = builtin;
    if (remove) remove.hidden = builtin;
    if (!builtin) refreshMapping();
  };

  // The field mapping is JSON, so it gets the studio's code editor.
  const mappingArea = $('#cms-source-mapping');
  const mappingCm = editors && mappingArea ? editors.mountCodeEditor(mappingArea, 'js') : null;
  const setMapping = (value) => {
    if (editors && mappingArea) editors.setCodeValue(mappingArea, value);
    else if (mappingArea) mappingArea.value = value;
    refreshMapping();
  };
  function refreshMapping() {
    if (mappingCm) setTimeout(() => mappingCm.refresh(), 0);
  }

  const selectSource = async (source) => {
    $('#cms-source-id').value = source.id;
    $('#cms-source-name').value = source.name || '';
    const builtin = source.adapter === 'builtin_posts';
    showRemoteFields(builtin);
    $('#cms-source-url').value = source.config?.url || '';
    $('#cms-source-list-path').value = source.config?.list_path || '';
    $('#cms-source-id-path').value = source.config?.id_path || 'id';
    setMapping(JSON.stringify(source.config?.mapping || {}, null, 2));
    const detail = await call(`sources?id=${encodeURIComponent(source.id)}`);
    const entries = detail.entries || [];
    $('#cms-entries').textContent = JSON.stringify(entries, null, 2);
  };

  const loadSources = async () => {
    const data = await call('sources');
    sources = data.sources || [];
    renderSources();
  };

  $('#cms-source-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = $('#cms-source-id').value;
    const builtin = $('#cms-source-remote')?.hidden;
    let mapping = {};
    if (!builtin) {
      const raw = $('#cms-source-mapping').value.trim();
      if (raw) {
        try {
          mapping = JSON.parse(raw);
        } catch {
          note('Mapping must be JSON', true);
          return;
        }
      }
    }
    const payload = {
      name: $('#cms-source-name').value,
      config: builtin ? {} : {
        url: $('#cms-source-url').value,
        list_path: $('#cms-source-list-path').value,
        id_path: $('#cms-source-id-path').value || 'id',
        mapping,
      },
    };
    if (id) payload.id = Number(id);
    try {
      const data = await call('sources', { method: 'POST', body: JSON.stringify(payload) });
      $('#cms-source-id').value = data.source.id;
      await loadSources();
      note('Source saved');
    } catch (error) {
      note(error.message || 'Save failed', true);
    }
  });

  $('#cms-source-sync')?.addEventListener('click', async () => {
    const id = $('#cms-source-id').value;
    if (!id) {
      note('Save a source first', true);
      return;
    }
    try {
      const data = await call('sources/sync', { method: 'POST', body: JSON.stringify({ id: Number(id) }) });
      $('#cms-entries').textContent = JSON.stringify(data.entries || [], null, 2);
      note(`Synced ${data.fetched} entries, applied to ${data.applied} blocks`);
    } catch (error) {
      note(error.message || 'Sync failed', true);
    }
  });

  $('#cms-source-delete')?.addEventListener('click', async () => {
    const id = $('#cms-source-id').value;
    if (!id) return;
    if (!(await askConfirm('Delete this source?', 'Delete'))) return;
    try {
      await call(`sources?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
      $('#cms-source-form').reset();
      setMapping('');
      $('#cms-source-id').value = '';
      $('#cms-entries').textContent = 'No source selected.';
      showRemoteFields(false);
      await loadSources();
      note('Source deleted');
    } catch (error) {
      note(error.message || 'Delete failed', true);
    }
  });

  // ---------------------------------------------------------------- media

  const closeMedia = () => {
    const modal = $('#cms-media');
    if (modal) modal.hidden = true;
    mediaPick = null;
  };

  $('#cms-media-close')?.addEventListener('click', closeMedia);

  // The studio library picker (Plugin API 3). Falls back to the plugin's own list.
  const legacyPick = () => new Promise((resolve) => {
    mediaPick = resolve;
    const modal = $('#cms-media');
    const list = $('#cms-media-list');
    if (!modal || !list) {
      resolve(null);
      return;
    }
    list.innerHTML = '';
    modal.hidden = false;
    call('media').then((data) => {
      const items = (data.media || []).filter((item) => !item.type || item.type === 'image');
      if (!items.length) {
        list.innerHTML = '<li><p class="muted">No images yet.</p></li>';
        return;
      }
      items.forEach((item) => {
        const li = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'event';
        button.textContent = item.filename || item.name || item.path || 'File';
        button.addEventListener('click', () => {
          const pick = mediaPick;
          mediaPick = null;
          closeMedia();
          if (pick) pick(item);
        });
        li.appendChild(button);
        list.appendChild(li);
      });
    }).catch((error) => {
      list.innerHTML = `<li><p class="muted">${escapeHtml(error.message || 'Media unavailable')}</p></li>`;
    });
  });

  const pickImage = async () => {
    if (typeof sneeze.studio?.pickMedia === 'function') {
      return sneeze.studio.pickMedia({ type: 'image' });
    }
    return legacyPick();
  };
  // API 9: choose several library images at once (null when the dialog is closed).
  const pickImages = async () => {
    if (typeof sneeze.studio?.pickMedia === 'function') {
      const items = await sneeze.studio.pickMedia({ type: 'image', multiple: true, max: 30 });
      return Array.isArray(items) ? items : items ? [items] : [];
    }
    const item = await legacyPick();
    return item ? [item] : [];
  };

  const uploadImages = async (files) => {
    const images = Array.from(files || []).filter((file) => file.type.startsWith('image/'));
    if (!images.length) return [];
    if (typeof sneeze.studio?.uploadMedia !== 'function') {
      throw new Error('Uploading here needs a newer Sneeze. Upload in Media, then pick the image from the library.');
    }
    note(images.length === 1 ? 'Uploading image…' : `Uploading ${images.length} images…`);
    const items = await sneeze.studio.uploadMedia(images, { tags: ['cms'] });
    note(items.length === 1 ? 'Image uploaded' : `${items.length} images uploaded`);
    return items || [];
  };

  // Media items carry the public path (uploads/…), which the published pages use.
  const mediaPath = (item) => (item && (item.path || item.url || item.src)) || '';

  const insertUploaded = async (files, range) => {
    try {
      const items = await uploadImages(files);
      if (items.length) body.insertImages(items, range);
    } catch (error) {
      note(error.message || 'Upload failed', true);
    }
  };

  const insertFromLibrary = async () => {
    const range = body.range();
    try {
      const items = await pickImages();
      if (items.length) body.insertImages(items, range);
    } catch (error) {
      note(error.message || 'Media unavailable', true);
    }
  };

  body = createBodyEditor(root, editors, {
    pick: insertFromLibrary,
    upload: insertUploaded,
    change: changed,
  });

  function setFeaturedPreview(src) {
    const figure = $('#cms-featured-figure');
    const img = $('#cms-featured-preview');
    const path = $('#cms-post-featured').value.trim();
    const url = src || (/^(https?:|data:|\/)/i.test(path) ? path : '');
    figure.hidden = !url;
    if (url) img.src = url;
    else img.removeAttribute('src');
  }
  const setFeatured = (item) => {
    $('#cms-post-featured').value = mediaPath(item);
    setFeaturedPreview(item ? imageSrc(item) : '');
    changed();
  };

  // Drop an image file on the featured image box to upload and use it.
  const featuredBox = $('#cms-featured-figure')?.closest('details');
  featuredBox?.addEventListener('dragover', (event) => {
    if ([...(event.dataTransfer?.types || [])].includes('Files')) {
      event.preventDefault();
      featuredBox.classList.add('is-drop');
    }
  });
  featuredBox?.addEventListener('dragleave', () => featuredBox.classList.remove('is-drop'));
  featuredBox?.addEventListener('drop', async (event) => {
    featuredBox.classList.remove('is-drop');
    const files = [...(event.dataTransfer?.files || [])].filter((file) => file.type.startsWith('image/'));
    if (!files.length) return;
    event.preventDefault();
    try {
      const [item] = await uploadImages(files.slice(0, 1));
      if (item) setFeatured(item);
    } catch (error) {
      note(error.message || 'Upload failed', true);
    }
  });

  $('#cms-pick-featured')?.addEventListener('click', async () => {
    try {
      const item = await pickImage();
      if (item) setFeatured(item);
    } catch (error) {
      note(error.message || 'Media unavailable', true);
    }
  });
  $('#cms-clear-featured')?.addEventListener('click', () => setFeatured(null));
  $('#cms-post-featured')?.addEventListener('change', () => setFeaturedPreview(''));
  $('#cms-pick-og')?.addEventListener('click', async () => {
    try {
      const item = await pickImage();
      if (item) {
        $('#cms-post-og-image').value = mediaPath(item);
        changed();
      }
    } catch (error) {
      note(error.message || 'Media unavailable', true);
    }
  });

  const featuredFile = $('#cms-upload-featured-file');
  $('#cms-upload-featured')?.addEventListener('click', () => featuredFile?.click());
  featuredFile?.addEventListener('change', async () => {
    try {
      const [item] = await uploadImages(featuredFile.files);
      if (item) setFeatured(item);
    } catch (error) {
      note(error.message || 'Upload failed', true);
    } finally {
      featuredFile.value = '';
    }
  });

  $('#cms-insert-image')?.addEventListener('click', insertFromLibrary);
  const bodyFile = $('#cms-upload-image-file');
  $('#cms-upload-image')?.addEventListener('click', () => {
    bodyFile.dataset.range = JSON.stringify(body.range() || null);
    bodyFile?.click();
  });
  bodyFile?.addEventListener('change', async () => {
    let range = null;
    try {
      range = JSON.parse(bodyFile.dataset.range || 'null');
    } catch {
      range = null;
    }
    const files = Array.from(bodyFile.files || []);
    bodyFile.value = '';
    await insertUploaded(files, range);
  });

  // Live preview beside the text: the same render as Preview, refreshed after typing stops.
  let splitOn = false;
  let splitTimer = 0;
  const splitPane = $('#cms-split');
  const splitFrame = $('#cms-split-frame');
  const sidePane = $('.cms-editor__side', root);
  async function renderSplit() {
    if (!splitOn || !splitFrame) return;
    const payload = formPayload();
    if (!payload.title) {
      splitFrame.srcdoc = '<p style="font:16px system-ui;color:#777;padding:1rem">Give the post a title to see it here.</p>';
      return;
    }
    try {
      const data = await call('posts/preview', { method: 'POST', body: JSON.stringify(payload) });
      splitFrame.srcdoc = data.html || '';
    } catch (error) {
      note(error.message || 'Preview failed', true);
    }
  }
  function scheduleSplit() {
    if (!splitOn) return;
    clearTimeout(splitTimer);
    splitTimer = setTimeout(renderSplit, 1500);
  }
  function setSplit(on) {
    splitOn = on;
    clearTimeout(splitTimer);
    if (splitPane) splitPane.hidden = !on;
    if (sidePane) sidePane.hidden = on;
    $('.cms-editor__layout', root)?.classList.toggle('is-split', on);
    const toggle = $('#cms-split-post');
    toggle?.setAttribute('aria-pressed', String(on));
    toggle?.classList.toggle('is-active', on);
    if (on) renderSplit();
  }
  $('#cms-split-post')?.addEventListener('click', () => setSplit(!splitOn));
  const DEVICE_WIDTH = { desktop: '100%', tablet: '768px', mobile: '390px' };
  root.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cms-devices] [data-device]');
    if (!button) return;
    button.parentElement.querySelectorAll('[data-device]').forEach((el) => el.classList.toggle('is-active', el === button));
    const frame = button.closest('.cms-preview__panel, .cms-editor__split')?.querySelector('iframe');
    if (frame) frame.style.maxWidth = DEVICE_WIDTH[button.dataset.device] || '100%';
  });

  // Preview the post as it is in the form, in the real Post template.
  const previewModal = $('#cms-post-preview-modal');
  const previewFrame = $('#cms-preview-frame');
  $('#cms-preview-close')?.addEventListener('click', () => {
    if (previewModal) previewModal.hidden = true;
  });
  previewModal?.addEventListener('click', (event) => {
    if (event.target === previewModal) previewModal.hidden = true;
  });
  $('#cms-preview-post')?.addEventListener('click', async () => {
    const payload = formPayload();
    if (!payload.title) {
      note('Give the post a title first', true);
      return;
    }
    try {
      const data = await call('posts/preview', { method: 'POST', body: JSON.stringify(payload) });
      if (previewFrame) previewFrame.srcdoc = data.html || '';
      if (previewModal) previewModal.hidden = false;
    } catch (error) {
      note(error.message || 'Preview failed', true);
    }
  });

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    if (previewModal && !previewModal.hidden) previewModal.hidden = true;
  });

  loadMe().then((data) => {
    me = data || {};
    setAdmin(me.role === 'admin');
    if (me.role === 'admin') design = wireDesign(root, call, note, editors, sneeze);
    return loadPosts().then(() => {
      // A reload on #post-12 or #new-post opens that post again.
      const match = window.location.hash.match(/^#(?:post-(\d+)|new-post)$/);
      if (match) openEditor(match[1] ? Number(match[1]) : 0);
      return me.role === 'admin' ? loadSources() : null;
    });
  }).catch((error) => note(`${error.message || 'CMS failed to load'}. Reload the page to try again.`, true));
}

function fillDatalist(list, values) {
  if (!list) return;
  const unique = [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b));
  list.innerHTML = unique.map((value) => `<option value="${escapeHtml(value)}"></option>`).join('');
}

function splitList(value) {
  if (Array.isArray(value)) return value;
  return String(value || '').split(',').map((item) => item.trim()).filter(Boolean);
}

function slugify(value) {
  return String(value || '').toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}

// Plain text of an HTML body, with a line break after each block.
function htmlText(html) {
  const marked = String(html || '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/(p|h[1-6]|li|blockquote|pre|div|figure|tr)>/gi, '$&\n');
  const doc = new DOMParser().parseFromString(`<body>${marked}</body>`, 'text/html');
  doc.querySelectorAll('script, style').forEach((el) => el.remove());
  return (doc.body.textContent || '').replace(/[ \t]+/g, ' ').replace(/\n\s*\n+/g, '\n').trim();
}



function formatDay(value) {
  const date = new Date(String(value || '').replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) return String(value || '');
  return date.toLocaleDateString(undefined, { dateStyle: 'medium' });
}

function wireDesign(root, call, note, editors, sneeze) {
  const panel = root.querySelector('#cms-panel-design');
  const frame = root.querySelector('#cms-design-frame');
  const optionsHost = root.querySelector('#cms-design-options');
  const fieldsHost = root.querySelector('#cms-design-fields');
  const postSelect = root.querySelector('#cms-design-post');
  const textarea = root.querySelector('#cms-design-textarea');
  const dirtyBadge = root.querySelector('#cms-design-dirty');
  const help = root.querySelector('#cms-design-help');
  const noteEl = root.querySelector('#cms-design-note');
  const HELP = {
    post: 'How every post file in posts/ looks. Changes apply to all posts the next time you publish.',
    posts: 'How posts.html looks, the page that lists every post. It also keeps itself up to date from posts/index.json.',
  };
  const MODES = { html: 'htmlmixed', css: 'css', js: 'javascript' };

  let state = null;
  let kind = 'post';
  let lang = 'html';
  let options = {};
  let code = {};
  const dirty = { options: false, post: false, posts: false };
  let loaded = null;
  let timer = 0;
  let previewSeq = 0;
  let cm = null;

  const setDirty = (key, value) => {
    dirty[key] = value;
    dirtyBadge.hidden = !(dirty.options || dirty.post || dirty.posts);
  };

  const editor = {
    get: () => (cm ? cm.getValue() : textarea.value),
    set: (value) => {
      if (cm) {
        cm.setValue(value);
        cm.setOption('mode', MODES[lang]);
      } else {
        textarea.value = value;
      }
    },
    insert: (text) => {
      if (cm) {
        cm.replaceSelection(text);
        cm.focus();
        return;
      }
      const start = textarea.selectionStart ?? textarea.value.length;
      const end = textarea.selectionEnd ?? start;
      textarea.setRangeText(text, start, end, 'end');
      textarea.focus();
      textarea.dispatchEvent(new Event('input'));
    },
  };

  const onCodeInput = () => {
    code[kind][lang] = editor.get();
    setDirty(kind, true);
    renderNote();
    schedulePreview();
  };

  const mountEditor = () => {
    if (cm || !editors || !editors.visualEditorsEnabled() || !editors.api.available().code) return;
    const details = root.querySelector('#cms-design-code');
    if (!details.open) return;
    const host = root.querySelector('#cms-design-editor');
    textarea.hidden = true;
    const mountedCode = editors.api.code(host, { value: textarea.value, mode: MODES[lang] });
    cm = mountedCode && mountedCode.kind === 'codemirror' ? mountedCode.cm : null;
    if (!cm) {
      if (mountedCode && typeof mountedCode.destroy === 'function') mountedCode.destroy();
      textarea.hidden = false;
      return;
    }
    cm.setOption('lineNumbers', true);
    cm.setOption('lineWrapping', true);
    cm.on('change', (instance, change) => {
      if (change.origin === 'setValue') return;
      onCodeInput();
    });
  };

  textarea.addEventListener('input', onCodeInput);

  const renderOptions = () => {
    optionsHost.innerHTML = '';
    let sharedHeading = false;
    state.schema.filter((option) => option.kind === kind || option.kind === 'both').forEach((option) => {
      if (option.kind === 'both' && !sharedHeading) {
        sharedHeading = true;
        const heading = document.createElement('h5');
        heading.className = 'cms-design__group';
        heading.textContent = 'Dates and reading time (both pages)';
        optionsHost.appendChild(heading);
      }
      const wrap = document.createElement('div');
      const id = `cms-design-opt-${option.key}`;
      let input;
      if (option.type === 'checkbox') {
        wrap.className = 'cms-design__check';
        input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = !!options[option.key];
        const label = document.createElement('label');
        label.htmlFor = id;
        label.textContent = option.label;
        input.id = id;
        wrap.append(input, label);
      } else {
        wrap.className = 'contact-form__field';
        const label = document.createElement('label');
        label.htmlFor = id;
        label.textContent = option.label;
        if (option.type === 'select') {
          input = document.createElement('select');
          option.choices.forEach((choice) => {
            const item = document.createElement('option');
            item.value = choice.value;
            item.textContent = choice.label;
            input.appendChild(item);
          });
        } else if (option.type === 'textarea') {
          input = document.createElement('textarea');
          input.rows = 2;
        } else if (option.type === 'number') {
          input = document.createElement('input');
          input.type = 'number';
          if (option.min !== undefined) input.min = option.min;
          if (option.max !== undefined) input.max = option.max;
        } else {
          input = document.createElement('input');
          input.type = 'text';
        }
        input.id = id;
        input.value = options[option.key] ?? '';
        wrap.append(label, input);
        if (option.help) {
          const small = document.createElement('small');
          small.className = 'muted';
          small.textContent = option.help;
          wrap.appendChild(small);
        }
      }
      const update = () => {
        options[option.key] = option.type === 'checkbox' ? input.checked : (option.type === 'number' ? Number(input.value || 0) : input.value);
        setDirty('options', true);
        schedulePreview(option.type === 'checkbox' || option.type === 'select' ? 0 : 300);
      };
      input.addEventListener(option.type === 'checkbox' || option.type === 'select' ? 'change' : 'input', update);
      optionsHost.appendChild(wrap);
    });
  };

  const renderFields = () => {
    fieldsHost.innerHTML = '';
    state.templates[kind].fields.forEach((field) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'cms-design__field';
      button.title = field.code;
      const label = document.createElement('span');
      label.textContent = field.label;
      const codeEl = document.createElement('code');
      codeEl.textContent = field.code.split('\n')[0];
      button.append(label, codeEl);
      button.addEventListener('click', () => {
        if (lang !== 'html') selectLang('html');
        editor.insert(field.code);
      });
      fieldsHost.appendChild(button);
    });
  };

  const renderNote = () => {
    const usesOptions = (code[kind]?.html || '').includes('cms.');
    noteEl.hidden = usesOptions;
    noteEl.textContent = usesOptions
      ? ''
      : 'This template has custom code that doesn’t read these options, so they change nothing. Reset the template to the default to use them.';
  };

  const selectLang = (next) => {
    lang = next;
    root.querySelectorAll('#cms-design-lang button').forEach((button) => {
      button.classList.toggle('is-active', button.dataset.lang === lang);
    });
    editor.set(code[kind][lang] || '');
  };

  // posts.html can be an ordinary page, edited with blocks in the page editor.
  let postsPage = null;
  const renderPostsPage = () => {
    const box = root.querySelector('#cms-design-page');
    box.hidden = kind !== 'posts';
    root.querySelector('#cms-design-page-open').textContent = postsPage ? 'Open posts.html in the page editor' : 'Edit posts.html as a page';
    root.querySelector('#cms-design-page-note').textContent = postsPage
      ? 'posts.html is a page now. The template below still draws the tag, category and author pages.'
      : 'Makes a page with a Posts list and Pagination block, so you can add or change blocks like on any page.';
  };
  root.querySelector('#cms-design-page-open')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      const data = await call('posts/page', { method: 'POST', body: '{}' });
      postsPage = { id: data.id };
      renderPostsPage();
      if (sneeze.studio && typeof sneeze.studio.openPage === 'function') {
        await sneeze.studio.openPage(Number(data.id));
      } else {
        note(`posts.html is the page “Posts” (open it under Pages).`);
      }
    } catch (error) {
      note(error.message || 'Could not open the page', true);
    } finally {
      button.disabled = false;
    }
  });

  const selectKind = (next) => {
    kind = next;
    root.querySelectorAll('#cms-design-kind button').forEach((button) => {
      button.classList.toggle('is-active', button.dataset.kind === kind);
    });
    help.textContent = HELP[kind];
    root.querySelector('#cms-design-post-field').hidden = kind !== 'post';
    renderPostsPage();
    renderOptions();
    renderFields();
    renderNote();
    selectLang('html');
    schedulePreview(0);
  };

  const preview = async () => {
    const seq = ++previewSeq;
    try {
      const data = await call('design/preview', {
        method: 'POST',
        body: JSON.stringify({
          kind,
          post_id: Number(postSelect.value) || 0,
          options,
          html: code[kind].html,
          css: code[kind].css,
          js: code[kind].js,
        }),
      });
      if (seq === previewSeq) frame.srcdoc = data.html || '';
    } catch (error) {
      if (seq === previewSeq) {
        frame.srcdoc = `<p style="font:14px sans-serif;padding:1rem;color:#b00">${escapeHtml(error.message || 'Preview failed')}</p>`;
      }
    }
  };

  function schedulePreview(delay = 400) {
    clearTimeout(timer);
    timer = setTimeout(preview, delay);
  }

  const apply = (data) => {
    state = data;
    options = { ...data.options };
    code = {};
    Object.keys(data.templates).forEach((key) => {
      const tpl = data.templates[key];
      code[key] = { html: tpl.html, css: tpl.css, js: tpl.js };
    });
    Object.keys(dirty).forEach((key) => setDirty(key, false));
    postsPage = data.posts_page || null;
    postSelect.innerHTML = '';
    if (!data.posts.length) {
      const item = document.createElement('option');
      item.value = '0';
      item.textContent = 'A sample post';
      postSelect.appendChild(item);
    }
    data.posts.forEach((post) => {
      const item = document.createElement('option');
      item.value = String(post.id);
      item.textContent = post.title;
      postSelect.appendChild(item);
    });
    selectKind(kind);
  };

  const load = async () => {
    apply(await call('design'));
  };

  const save = async () => {
    let data = null;
    if (dirty.options) {
      data = await call('design/options', { method: 'POST', body: JSON.stringify({ options }) });
    }
    for (const key of ['post', 'posts']) {
      if (!dirty[key]) continue;
      data = await call('design/template', { method: 'POST', body: JSON.stringify({ kind: key, ...code[key] }) });
    }
    if (data) apply(data);
  };

  root.querySelector('#cms-design-kind').addEventListener('click', (event) => {
    const button = event.target.closest('[data-kind]');
    if (button) selectKind(button.dataset.kind);
  });
  root.querySelector('#cms-design-lang').addEventListener('click', (event) => {
    const button = event.target.closest('[data-lang]');
    if (button) selectLang(button.dataset.lang);
  });
  root.querySelector('#cms-design-device').addEventListener('click', (event) => {
    const button = event.target.closest('[data-device]');
    if (!button) return;
    root.querySelectorAll('#cms-design-device button').forEach((item) => {
      item.classList.toggle('is-active', item === button);
    });
    root.querySelector('#cms-design-preview').classList.toggle('is-mobile', button.dataset.device === 'mobile');
  });
  root.querySelector('#cms-design-code').addEventListener('toggle', () => {
    mountEditor();
    if (cm) cm.refresh();
  });
  postSelect.addEventListener('change', () => schedulePreview(0));

  root.querySelector('#cms-design-save').addEventListener('click', async () => {
    try {
      await save();
      note('Design saved. Publish posts to update the live pages.');
    } catch (error) {
      note(error.message || 'Save failed', true);
    }
  });
  root.querySelector('#cms-design-publish').addEventListener('click', async () => {
    try {
      await save();
      const data = await call('posts/publish', { method: 'POST', body: '{}' });
      note(`Design saved and ${data.posts?.length || 0} posts published`);
    } catch (error) {
      note(error.message || 'Publish failed', true);
    }
  });
  root.querySelector('#cms-design-reset').addEventListener('click', async () => {
    const label = kind === 'post' ? 'Post page' : 'post list';
    if (!(await askConfirm(`Replace the ${label} template with the default? Your code changes to it are lost.`, 'Replace'))) return;
    try {
      const data = await call('design/template', { method: 'POST', body: JSON.stringify({ kind, reset: true }) });
      const keepOptions = dirty.options ? { ...options } : null;
      apply(data);
      if (keepOptions) {
        options = keepOptions;
        setDirty('options', true);
        renderOptions();
        schedulePreview(0);
      }
      note('Template reset to the default');
    } catch (error) {
      note(error.message || 'Reset failed', true);
    }
  });

  return {
    open() {
      if (!loaded) {
        loaded = load().catch((error) => {
          loaded = null;
          note(error.message || 'Design failed to load', true);
        });
      } else if (state) {
        schedulePreview(0);
      }
    },
  };
}

function wireBind(sneeze) {
  const root = document.getElementById('cms-bind');
  if (!root) return;
  const sourceSelect = root.querySelector('#cms-bind-source');
  const entrySelect = root.querySelector('#cms-bind-entry');
  const entryField = root.querySelector('#cms-bind-entry-field');
  const help = root.querySelector('#cms-bind-help');
  const cache = {};
  let sources = [];
  let block = null;
  let rendering = false;

  const call = async (path, options) => {
    const data = await sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
    if (data && data.ok === false) throw new Error(data.error || 'Request failed');
    return data;
  };

  const findBlock = (nodes, id) => {
    for (const node of nodes || []) {
      if (String(node.id) === String(id)) return node;
      const child = findBlock(node.children, id);
      if (child) return child;
    }
    return null;
  };

  const currentBlock = (payload) => {
    if (payload && Object.prototype.hasOwnProperty.call(payload, 'block')) {
      return payload.block || null;
    }
    const state = sneeze.studio.getState();
    if (!state.selectedId) return null;
    return findBlock(state.page?.blocks, state.selectedId);
  };

  const entriesFor = async (sourceId) => {
    if (!sourceId) return [];
    if (cache[sourceId]) return cache[sourceId];
    const data = await call(`sources?id=${encodeURIComponent(sourceId)}`);
    cache[sourceId] = data.entries || [];
    return cache[sourceId];
  };

  const render = async () => {
    rendering = true;
    const isList = isCmsList(block);
    const binding = block?.data?._cms || {};
    // The Write tab already says when nothing is selected, so the panel only shows for a block.
    root.hidden = !block;
    help.textContent = !block
      ? 'Select a block to bind it to the CMS.'
      : (isList
        ? 'Bind a source to list cached entries at compile time.'
        : 'Bind a cached entry to fill this block’s fields.');
    sourceSelect.disabled = !block;
    sourceSelect.innerHTML = '';
    const none = document.createElement('option');
    none.value = '';
    none.textContent = 'None';
    sourceSelect.appendChild(none);
    sources.forEach((source) => {
      const option = document.createElement('option');
      option.value = String(source.id);
      option.textContent = `${source.name} (${source.adapter})`;
      sourceSelect.appendChild(option);
    });
    sourceSelect.value = binding.source_id ? String(binding.source_id) : '';
    entryField.hidden = !block || isList;
    if (block && !isList) {
      try {
        await fillEntries(sourceSelect.value, binding.entry_key || '');
      } catch (error) {
        sneeze.studio.notify(error.message || 'Could not load entries', true);
      }
    } else {
      entrySelect.innerHTML = '';
    }
    rendering = false;
  };

  const writeBinding = async () => {
    if (rendering || !block) return;
    const isList = isCmsList(block);
    const sourceId = sourceSelect.value ? Number(sourceSelect.value) : 0;
    const partial = {
      _cms: {
        source_id: sourceId,
        entry_key: isList ? null : (entrySelect.value || null),
      },
    };
    if (!isList && entrySelect.value && sourceId) {
      const entries = cache[String(sourceId)] || [];
      const entry = entries.find((item) => String(item.external_id) === String(entrySelect.value));
      if (entry?.data) Object.assign(partial, entry.data);
      partial._cms = {
        source_id: sourceId,
        entry_key: entrySelect.value,
      };
    }
    sneeze.studio.patchBlockData(block.id, partial);
    const state = sneeze.studio.getState();
    block = findBlock(state.page?.blocks, block.id) || block;
  };

  const fillEntries = async (sourceId, selected) => {
    entrySelect.innerHTML = '';
    const empty = document.createElement('option');
    empty.value = '';
    empty.textContent = 'Select entry…';
    entrySelect.appendChild(empty);
    if (!sourceId) return;
    const entries = await entriesFor(sourceId);
    entries.forEach((entry) => {
      const option = document.createElement('option');
      option.value = String(entry.external_id);
      option.textContent = entry.data?.title || entry.data?.name || entry.external_id;
      entrySelect.appendChild(option);
    });
    entrySelect.value = selected ? String(selected) : '';
  };

  sourceSelect.addEventListener('change', async () => {
    if (rendering || !block) return;
    const isList = isCmsList(block);
    if (!isList) {
      try {
        await fillEntries(sourceSelect.value, '');
      } catch (error) {
        sneeze.studio.notify(error.message || 'Could not load entries', true);
      }
    }
    await writeBinding();
  });

  entrySelect.addEventListener('change', () => {
    writeBinding();
  });

  sneeze.studio.on('selection', (payload) => {
    block = currentBlock(payload);
    render();
  });

  call('sources').then((data) => {
    sources = data.sources || [];
    block = currentBlock(sneeze.studio.getState());
    return render();
  }).catch((error) => {
    sneeze.studio.notify(error.message || 'CMS binding failed', true);
  });
}

// The studio's editors (Plugin API 6, sneeze.editors): Quill for rich text and
// CodeMirror for code, following the studio's "Visual editors" setting. Null
// when the studio has none, and the CMS falls back to plain text boxes.
function studioEditors(sneeze) {
  const ed = sneeze && sneeze.editors;
  if (!ed || typeof ed.available !== 'function') return null;
  const mounted = new WeakMap();
  const CODE_MODES = { js: 'javascript', css: 'css', html: 'htmlmixed', json: 'javascript' };
  return {
    api: ed,
    visualEditorsEnabled: () => Boolean(ed.available().visual),
    // A CodeMirror over a textarea, kept in sync with it. Returns the CodeMirror instance or null.
    mountCodeEditor(textarea, lang) {
      const can = ed.available();
      if (!can.visual || !can.code || !textarea) return null;
      const host = document.createElement('div');
      host.className = 'cms-code-host';
      textarea.insertAdjacentElement('afterend', host);
      const editor = ed.code(host, {
        mode: CODE_MODES[lang] || lang,
        value: textarea.value,
        onChange: (value) => {
          textarea.value = value;
          textarea.dispatchEvent(new Event('input'));
        },
      });
      if (!editor || editor.kind !== 'codemirror') {
        if (editor && typeof editor.destroy === 'function') editor.destroy();
        host.remove();
        return null;
      }
      textarea.hidden = true;
      mounted.set(textarea, editor);
      return editor.cm;
    },
    setCodeValue(textarea, value) {
      textarea.value = value;
      const editor = mounted.get(textarea);
      if (editor) editor.setValue(value);
    },
  };
}

const QUILL_TOOLBAR = [
  [{ header: [2, 3, false] }],
  ['bold', 'italic'],
  [{ list: 'ordered' }, { list: 'bullet' }],
  ['link', 'blockquote', 'image'],
  ['clean'],
];
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/svg+xml'];

function emptyHtml(html) {
  const compact = String(html || '').trim().replace(/\s+/g, ' ');
  return compact === '' || compact === '<p></p>' || compact === '<p><br></p>' || compact === '<p><br/></p>';
}

function imageAlt(item) {
  return String(item.alt || item.title || item.filename || '').replace(/\.[a-z0-9]+$/i, '').trim();
}

// In the editor, images use the studio URL so they show; the server stores the
// public uploads/ path when the post is saved.
function imageSrc(item) {
  return String((item && (item.url || item.path || item.src)) || '');
}

/**
 * The post body. Quill, like the rest of the studio, when it is loaded and the
 * visual editors setting is on; otherwise a plain HTML textarea.
 */
function createBodyEditor(root, editors, { pick, upload, change = () => {} }) {
  const host = root.querySelector('#cms-body-editor');
  const textarea = root.querySelector('#cms-post-body');
  const hint = root.querySelector('#cms-post-body-note');
  const settingOn = !editors || editors.visualEditorsEnabled();
  const normalize = (html) => {
    const clean = String(html || '').replace(/&nbsp;/g, ' ');
    return emptyHtml(clean) ? '' : clean.trim();
  };

  // The studio mounts its own Quill (sneeze.editors.richText), so the post body
  // gets the same editor, formats and toolbar look as the rest of the studio.
  let rich = null;
  if (settingOn && editors && editors.api.available().quill && host) {
    const mount = document.createElement('div');
    host.appendChild(mount);
    rich = editors.api.richText(mount, {
      placeholder: 'Write the post here…',
      toolbar: { container: QUILL_TOOLBAR, handlers: { image: () => pick() } },
    });
    if (!rich || rich.kind !== 'quill' || !rich.quill) {
      if (rich && typeof rich.destroy === 'function') rich.destroy();
      mount.remove();
      rich = null;
    }
  }
  if (rich) {
    const quill = rich.quill;
    // Pasted and dropped images go to the media library instead of into the post as data.
    const uploader = quill.getModule('uploader');
    if (uploader && uploader.options) {
      uploader.options.mimetypes = IMAGE_TYPES;
      uploader.options.handler = (range, files) => upload(files, range);
    }
    host.hidden = false;
    textarea.hidden = true;
    if (hint) hint.hidden = true;
    // Where the cursor was last, so Insert image puts the image there after a click elsewhere.
    let lastRange = null;
    quill.on('selection-change', (range) => {
      if (range) lastRange = range;
    });
    quill.on('text-change', (delta, old, source) => {
      if (source === 'user') change();
    });
    // Quill drops files only when they land right on a line of text. Take every
    // image drop here instead, at the line under the pointer or at the cursor.
    const endRange = () => ({ index: Math.max(quill.getLength() - 1, 0), length: 0 });
    const dropRange = (event) => {
      let native = null;
      if (document.caretRangeFromPoint) {
        native = document.caretRangeFromPoint(event.clientX, event.clientY);
      } else if (document.caretPositionFromPoint) {
        const pos = document.caretPositionFromPoint(event.clientX, event.clientY);
        if (pos) {
          native = document.createRange();
          native.setStart(pos.offsetNode, pos.offset);
          native.setEnd(pos.offsetNode, pos.offset);
        }
      }
      try {
        const normalized = native && quill.selection.normalizeNative(native);
        if (normalized) return quill.selection.normalizedToRange(normalized);
      } catch {
        // fall through to the cursor
      }
      return lastRange || endRange();
    };
    const droppedImages = (event) => Array.from(event.dataTransfer?.files || []).filter((file) => file.type.startsWith('image/'));
    quill.container.addEventListener('dragover', (event) => {
      if (Array.from(event.dataTransfer?.types || []).includes('Files')) event.preventDefault();
    }, true);
    quill.container.addEventListener('drop', (event) => {
      const files = droppedImages(event);
      if (!files.length) return;
      event.preventDefault();
      event.stopPropagation();
      upload(files, dropRange(event));
    }, true);
    // Pasting a web address over selected text makes it a link.
    quill.root.addEventListener('paste', (event) => {
      const range = quill.getSelection();
      const text = (event.clipboardData?.getData('text/plain') || '').trim();
      if (range && range.length > 0 && /^https?:\/\/\S+$/i.test(text)) {
        event.preventDefault();
        event.stopPropagation();
        quill.formatText(range.index, range.length, 'link', text, 'user');
      }
    }, true);

    // Type "/" at the start of an empty line for a menu of blocks to insert.
    const slashItems = [
      ['Heading', 'heading 2', () => ['header', 2]],
      ['Subheading', 'heading 3', () => ['header', 3]],
      ['Quote', 'quote blockquote', () => ['blockquote', true]],
      ['Code block', 'code', () => ['code-block', true]],
      ['Bulleted list', 'list bullets', () => ['list', 'bullet']],
      ['Numbered list', 'list numbers', () => ['list', 'ordered']],
      ['Image', 'picture photo', null],
    ];
    const menu = document.createElement('div');
    menu.className = 'cms-slash';
    menu.setAttribute('role', 'listbox');
    menu.hidden = true;
    host.style.position = 'relative';
    host.appendChild(menu);
    let slashAt = -1;
    let slashPick = 0;
    let slashList = [];
    const closeSlash = () => {
      menu.hidden = true;
      slashAt = -1;
    };
    const drawSlash = () => {
      menu.innerHTML = slashList.map(([label], i) => `<button type="button" role="option" class="${i === slashPick ? 'is-active' : ''}" data-slash="${i}">${label}</button>`).join('');
    };
    const runSlash = (index) => {
      const entry = slashList[index];
      if (!entry || slashAt < 0) return;
      const sel = quill.getSelection();
      const end = sel ? sel.index : slashAt + 1;
      quill.deleteText(slashAt, end - slashAt, 'user');
      const at = slashAt;
      closeSlash();
      if (entry[2] === null) {
        lastRange = { index: at, length: 0 };
        pick();
      } else {
        const [format, value] = entry[2]();
        quill.formatLine(at, 1, format, value, 'user');
        quill.setSelection(at, 0);
      }
    };
    quill.on('text-change', (delta, old, source) => {
      if (source !== 'user') return;
      const sel = quill.getSelection();
      if (!sel) return closeSlash();
      const [line, offset] = quill.getLine(sel.index);
      const text = line ? line.domNode.textContent : '';
      const m = /^\/([a-z ]*)$/i.exec(text);
      if (!m || offset !== text.length) return closeSlash();
      slashAt = sel.index - offset;
      const query = m[1].toLowerCase().trim();
      slashList = slashItems.filter(([label, words]) => !query || label.toLowerCase().includes(query) || words.includes(query));
      if (!slashList.length) return closeSlash();
      slashPick = Math.min(slashPick, slashList.length - 1);
      const bounds = quill.getBounds(sel.index);
      menu.style.top = `${bounds.bottom + 4}px`;
      menu.style.left = `${Math.max(bounds.left, 0)}px`;
      menu.hidden = false;
      drawSlash();
      return undefined;
    });
    quill.root.addEventListener('keydown', (event) => {
      if (menu.hidden) return;
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        slashPick = (slashPick + (event.key === 'ArrowDown' ? 1 : slashList.length - 1)) % slashList.length;
        drawSlash();
      } else if (event.key === 'Enter' || event.key === 'Tab') {
        event.preventDefault();
        event.stopPropagation();
        runSlash(slashPick);
      } else if (event.key === 'Escape') {
        event.stopPropagation();
        closeSlash();
      }
    }, true);
    menu.addEventListener('mousedown', (event) => {
      const item = event.target.closest('[data-slash]');
      if (!item) return;
      event.preventDefault();
      runSlash(Number(item.dataset.slash));
    });
    quill.on('selection-change', (range) => {
      if (!range) closeSlash();
    });

    const read = () => (typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML() : quill.root.innerHTML);
    return {
      quill,
      focus: () => quill.focus(),
      get: () => normalize(read()),
      set: (html) => {
        lastRange = null;
        if (emptyHtml(html)) quill.setText('', 'silent');
        else quill.setContents(quill.clipboard.convert({ html: String(html) }), 'silent');
        quill.history.clear();
      },
      range: () => quill.getSelection() || lastRange || endRange(),
      insertHtml: (html) => {
        const range = quill.getSelection() || lastRange || endRange();
        if (range.length) quill.deleteText(range.index, range.length, 'user');
        quill.clipboard.dangerouslyPasteHTML(range.index, String(html), 'user');
      },
      selectionHtml: () => {
        const range = quill.getSelection() || lastRange;
        return range && range.length && typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML(range.index, range.length) : '';
      },
      insertImages: (items, range) => {
        let index = range && typeof range.index === 'number' ? range.index : Math.max(quill.getLength() - 1, 0);
        if (range && range.length) quill.deleteText(range.index, range.length, 'user');
        items.forEach((item) => {
          const src = imageSrc(item);
          if (!src) return;
          quill.insertEmbed(index, 'image', src, 'user');
          const alt = imageAlt(item);
          if (alt) quill.formatText(index, 1, 'alt', alt, 'user');
          index += 1;
        });
        quill.setSelection(index, 0, 'user');
      },
    };
  }

  if (host) host.hidden = true;
  textarea.hidden = false;
  if (hint) {
    hint.hidden = false;
    hint.textContent = settingOn
      ? 'The text editor could not load, so the body is edited as HTML.'
      : 'Visual editors are off in Settings, so the body is edited as HTML.';
  }
  const hasFiles = (event) => Array.from(event.dataTransfer?.types || []).includes('Files');
  textarea.addEventListener('dragover', (event) => {
    if (!hasFiles(event)) return;
    event.preventDefault();
    textarea.classList.add('is-dropping');
  });
  textarea.addEventListener('dragleave', () => textarea.classList.remove('is-dropping'));
  textarea.addEventListener('drop', (event) => {
    textarea.classList.remove('is-dropping');
    if (!hasFiles(event)) return;
    event.preventDefault();
    upload(event.dataTransfer.files, null);
  });
  textarea.addEventListener('paste', (event) => {
    const files = Array.from(event.clipboardData?.files || []).filter((file) => file.type.startsWith('image/'));
    if (!files.length) return;
    event.preventDefault();
    upload(files, null);
  });
  return {
    quill: null,
    focus: () => textarea.focus(),
    get: () => textarea.value,
    set: (html) => {
      textarea.value = String(html || '');
    },
    range: () => null,
    insertHtml: (html) => {
      const start = textarea.selectionStart ?? textarea.value.length;
      const end = textarea.selectionEnd ?? start;
      textarea.setRangeText(String(html), start, end, 'end');
      textarea.focus();
    },
    selectionHtml: () => textarea.value.slice(textarea.selectionStart ?? 0, textarea.selectionEnd ?? 0),
    insertImages: (items) => {
      const html = items.filter((item) => imageSrc(item)).map((item) => (
        `<p><img src="${escapeHtml(imageSrc(item))}" alt="${escapeHtml(imageAlt(item))}"></p>`
      )).join('\n');
      if (!html) return;
      const start = textarea.selectionStart ?? textarea.value.length;
      const end = textarea.selectionEnd ?? start;
      const before = textarea.value.slice(0, start);
      const pad = before && !before.endsWith('\n') ? '\n' : '';
      textarea.setRangeText(`${pad}${html}\n`, start, end, 'end');
      textarea.focus();
    },
  };
}

function isCmsList(block) {
  const slug = String(block?.block_type?.slug || '');
  return slug === 'cms_list' || slug === 'cms-list';
}

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
  }[ch]));
}

// "2026-11-30 14:05:00" from the server, as a datetime-local value.
function toLocalInput(value) {
  const match = String(value || '').match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);
  return match ? `${match[1]}T${match[2]}` : '';
}

function formatWhen(value) {
  const date = new Date(String(value || '').replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) return String(value || '');
  return date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

// ------------------------------------------------------------------ dashboard
// Under the studio dashboard: drafts to finish, what is scheduled, and the newest posts.
function wireDashboard(sneeze, root) {
  const call = (path, options) => sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
  const open = (id) => {
    if (sneeze.studio && typeof sneeze.studio.openPage === 'function') sneeze.studio.openPage(id);
  };
  const row = (post, when) => `<li><button type="button" class="cms-dash__post" data-id="${Number(post.id)}"><strong>${escapeHtml(post.title || 'Untitled')}</strong><span class="muted">${escapeHtml(when)}</span></button></li>`;
  const render = (posts) => {
    const drafts = posts.filter((p) => p.status !== 'published').slice(0, 5);
    const scheduled = posts.filter((p) => p.scheduled).sort((a, b) => String(a.published_at).localeCompare(String(b.published_at))).slice(0, 5);
    const live = posts.filter((p) => p.status === 'published' && !p.scheduled).slice(0, 5);
    const list = (title, items, when) => (items.length
      ? `<div class="cms-dash__col"><h3>${title}</h3><ul>${items.map((p) => row(p, when(p))).join('')}</ul></div>`
      : '');
    root.innerHTML = `<div class="cms-dash__bar"><strong>Posts</strong><span class="muted">${live.length ? '' : 'Nothing published yet.'}</span><button type="button" class="btn btn--primary btn--sm" data-cms-dash-new>New post</button></div>`
      + `<div class="cms-dash__cols">${list('Drafts', drafts, (p) => `edited ${formatWhen(p.updated_at)}`)}${list('Scheduled', scheduled, (p) => formatWhen(p.published_at))}${list('Latest', live, (p) => formatWhen(p.published_at))}</div>`;
  };
  root.addEventListener('click', (event) => {
    const post = event.target.closest('[data-id]');
    if (post) open(Number(post.dataset.id));
    if (event.target.closest('[data-cms-dash-new]')) {
      if (sneeze.studio && sneeze.studio.openWorkspace) sneeze.studio.openWorkspace(`plugin-${sneeze.plugin.id}-cms`);
      window.dispatchEvent(new CustomEvent('cms:open-post', { detail: 0 }));
    }
  });
  call('posts').then(async (data) => {
    render((data && data.posts) || []);
    try {
      const stats = await call('stats');
      const pages = (stats && stats.pages || []).filter((p) => p.pageviews > 0).slice(0, 5);
      if (stats && stats.configured && pages.length) {
        root.insertAdjacentHTML('beforeend', `<div class="cms-dash__col"><h3>Most read, 30 days</h3><ul>${pages.map((p) => `<li><button type="button" class="cms-dash__post" data-id="${Number(p.id)}"><strong>${escapeHtml(p.title)}</strong><span class="muted">${p.pageviews} views · ${p.visitors} visitors</span></button></li>`).join('')}</ul></div>`);
      }
    } catch {
      // No stats: the panel is complete without them.
    }
  }).catch(() => {
    root.innerHTML = '<p class="muted">Posts could not be loaded.</p>';
  });
}

// ------------------------------------------------------------------- side tab
// Pro mode edits a post in the canvas. This tab holds what the page settings do
// not: status, excerpt, series, pin and author link, and a way back to the post editor.
function wireSideTab(sneeze, root) {
  const call = (path, options) => sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
  let postId = 0;
  const show = async (page) => {
    postId = page && page.page_kind === 'cms.post' ? Number(page.id) : 0;
    if (!postId) {
      root.innerHTML = '<p class="muted">This tab shows the post settings when a post is open. Posts are listed in the CMS workspace.</p>';
      return;
    }
    let post;
    try {
      post = (await call(`posts?id=${postId}`)).post;
    } catch (error) {
      root.innerHTML = `<p class="muted">${escapeHtml(error.message || 'The post could not be loaded.')}</p>`;
      return;
    }
    const state = post.status !== 'published' ? 'Draft' : (post.scheduled ? `Scheduled for ${formatWhen(post.published_at)}` : 'Published');
    root.innerHTML = `
      <p><span class="cms-pill">${escapeHtml(state)}</span>${post.address ? ` <a href="${escapeHtml(post.address)}" target="_blank" rel="noopener">${escapeHtml(post.address)}</a>` : ''}</p>
      <div class="contact-form__field"><label for="cms-side-excerpt">Excerpt</label><textarea id="cms-side-excerpt" rows="3">${escapeHtml(post.excerpt || '')}</textarea></div>
      <div class="contact-form__field"><label for="cms-side-series">Series</label><input type="text" id="cms-side-series" value="${escapeHtml(post.series || '')}"></div>
      <div class="contact-form__field"><label for="cms-side-author-url">Author link</label><input type="url" id="cms-side-author-url" value="${escapeHtml(post.author_url || '')}"></div>
      <label class="cms-check"><input type="checkbox" id="cms-side-pinned"${post.pinned ? ' checked' : ''}> Pin to the top of the lists</label>
      <p class="cms-side__actions"><button type="button" class="btn btn--primary btn--sm" data-cms-side-save>Save post details</button><button type="button" class="btn btn--ghost btn--sm" data-cms-side-editor>Open in post editor</button></p>
      <p class="muted cms-side__help">Author, date, categories, tags and image are in the page settings. Publish from the top bar as with any page.</p>`;
  };
  root.addEventListener('click', async (event) => {
    if (!postId) return;
    if (event.target.closest('[data-cms-side-editor]')) {
      if (sneeze.studio && sneeze.studio.openWorkspace) sneeze.studio.openWorkspace(`plugin-${sneeze.plugin.id}-cms`);
      window.dispatchEvent(new CustomEvent('cms:open-post', { detail: postId }));
      return;
    }
    if (!event.target.closest('[data-cms-side-save]')) return;
    try {
      await call('posts/details', {
        method: 'POST',
        body: JSON.stringify({
          id: postId,
          excerpt: root.querySelector('#cms-side-excerpt').value,
          series: root.querySelector('#cms-side-series').value,
          author_url: root.querySelector('#cms-side-author-url').value,
          pinned: root.querySelector('#cms-side-pinned').checked,
        }),
      });
      if (sneeze.studio && sneeze.studio.notify) sneeze.studio.notify('Post details saved');
    } catch (error) {
      if (sneeze.studio && sneeze.studio.notify) sneeze.studio.notify(error.message || 'Could not save', true);
    }
  });
  if (sneeze.studio && typeof sneeze.studio.on === 'function') {
    sneeze.studio.on('page', show);
    const state = typeof sneeze.studio.getState === 'function' ? sneeze.studio.getState() : null;
    show(state && state.page);
  }
}
