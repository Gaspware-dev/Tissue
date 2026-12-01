export default async function boot(sneeze) {
  const editors = await loadEditors();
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

  const call = async (path, options) => {
    const data = await sneeze.api(`api/plugin/${sneeze.plugin.id}/${path}`, options);
    if (data && data.ok === false) {
      throw new Error(data.error || 'Request failed');
    }
    return data;
  };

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

  let filter = 'all';
  let search = '';
  const selected = new Set();
  const isScheduled = (post) => post.status === 'published' && !!post.scheduled;
  const isLive = (post) => post.status === 'published' && !post.scheduled;
  const FILTERS = {
    all: () => true,
    published: isLive,
    scheduled: isScheduled,
    draft: (post) => post.status !== 'published',
    pinned: (post) => !!post.pinned,
  };
  const matchesSearch = (post) => {
    if (!search) return true;
    const hay = [post.title, post.slug, post.series, ...(post.tags || []), ...(post.categories || []), post.author_name]
      .join(' ').toLowerCase();
    return search.split(/\s+/).every((word) => hay.includes(word));
  };
  const visibleRows = () => (filter === 'trash' ? trash : posts.filter(FILTERS[filter] || FILTERS.all)).filter(matchesSearch);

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
    fillDatalist($('#cms-term-list'), [...terms, ...series]);
    fillDatalist($('#cms-series-list'), [...series]);
  };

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
        : '';
      tr.innerHTML = `<td class="cms-table__check"><input type="checkbox" data-select="${id}" aria-label="Select ${escapeHtml(post.title)}"${selected.has(id) ? ' checked' : ''}></td>`
        + `<td>${title}${badges.length ? `<span class="cms-badges">${badges.join('')}</span>` : ''}${actions}</td>`
        + `<td class="cms-table__status cms-status--${filter === 'trash' ? 'trash' : (isScheduled(post) ? 'scheduled' : post.status)}">${escapeHtml(statusLabel(post))}</td>`
        + `<td class="cms-table__hide-sm muted">${escapeHtml(terms)}</td>`
        + `<td class="muted">${escapeHtml(formatDay(filter === 'trash' ? post.trashed_at : (post.published_at || post.updated_at)))}</td>`;
      list.appendChild(tr);
    });
    const empty = $('#cms-post-empty');
    empty.hidden = rows.length > 0;
    empty.textContent = search ? 'No posts match the search.' : (filter === 'trash' ? 'The trash is empty.' : 'No posts here yet.');
    $('#cms-trash-note').hidden = filter !== 'trash';
    $('#cms-empty-trash').hidden = trash.length === 0;
    renderCounts();
    renderBulk();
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
    renderPosts();
    loadFound().catch(() => {});
  };

  $('#cms-post-filter')?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-filter]');
    if (!button) return;
    filter = button.dataset.filter;
    root.querySelectorAll('#cms-post-filter [data-filter]').forEach((el) => el.classList.toggle('is-active', el === button));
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

  $('#cms-post-search')?.addEventListener('input', (event) => {
    search = event.target.value.trim().toLowerCase();
    renderPosts();
  });

  $('#cms-post-list')?.addEventListener('change', (event) => {
    const box = event.target.closest('[data-select]');
    if (!box) return;
    const id = Number(box.dataset.select);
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
    if (action === 'purge' && !window.confirm(`Delete ${ids.length === 1 ? 'this post' : `these ${ids.length} posts`} for good? This cannot be undone.`)) return;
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
    try {
      if (restore) {
        const data = await call('posts/restore', { method: 'POST', body: JSON.stringify({ id: Number(restore.dataset.restore) }) });
        await loadTrash();
        await loadPosts();
        note(`Restored “${data.post?.title || ''}” as a draft`);
      } else if (purge) {
        if (!window.confirm('Delete this post for good? This cannot be undone.')) return;
        await call(`posts/trash?id=${encodeURIComponent(purge.dataset.purge)}`, { method: 'DELETE' });
        await loadTrash();
        await loadPosts();
        note('Post deleted for good');
      }
    } catch (error) {
      note(error.message || 'That did not work', true);
    }
  });

  $('#cms-empty-trash')?.addEventListener('click', async () => {
    if (!window.confirm(`Delete all ${trash.length} posts in the trash for good? This cannot be undone.`)) return;
    try {
      await call('posts/trash?all=1', { method: 'DELETE' });
      await loadTrash();
      await loadPosts();
      note('Trash emptied');
    } catch (error) {
      note(error.message || 'Could not empty the trash', true);
    }
  });

  $('#cms-publish-posts')?.addEventListener('click', async () => {
    try {
      const data = await call('posts/publish', { method: 'POST', body: '{}' });
      note(`Published ${data.posts?.length || 0} posts`);
      loadFound().catch(() => {});
    } catch (error) {
      note(error.message || 'Publish failed', true);
    }
  });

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
  let revisions = [];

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

  const fillPost = (post) => {
    $('#cms-post-id').value = post.id || '';
    titleInput.value = post.title || '';
    $('#cms-post-slug').value = post.slug || '';
    $('#cms-post-status').value = post.status || 'draft';
    body.set(post.body_editor ?? post.body_html ?? '');
    $('#cms-post-excerpt').value = post.excerpt || '';
    $('#cms-post-featured').value = post.featured_image || '';
    $('#cms-post-author-name').value = post.author_name || '';
    $('#cms-post-author-url').value = post.author_url || '';
    $('#cms-post-categories').value = (post.categories || []).join(', ');
    $('#cms-post-tags').value = (post.tags || []).join(', ');
    $('#cms-post-series').value = post.series || '';
    $('#cms-post-pinned').checked = !!post.pinned;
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
  };
  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  window.addEventListener('beforeunload', () => {
    if (!form.hidden) autosave();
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
    window.scrollTo?.({ top: 0 });
    if (!id) titleInput.focus();
    autoGrow();
  };

  const closeEditor = async () => {
    if (dirty) autosave();
    clearTimeout(autosaveTimer);
    current = null;
    showEditor(false);
    await loadPosts().catch((error) => note(error.message || 'Could not load posts', true));
  };

  $('#cms-new-post')?.addEventListener('click', () => openEditor(0));
  $('#cms-editor-back')?.addEventListener('click', closeEditor);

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

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    save(false);
  });
  $('#cms-save-publish')?.addEventListener('click', () => save(true));
  form.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      save(false);
    }
  });

  $('#cms-delete-post')?.addEventListener('click', async () => {
    const id = $('#cms-post-id').value;
    if (!id) {
      storeDraft(0, null);
      await closeEditor();
      return;
    }
    if (!window.confirm('Move this post to the trash? You can restore it for 30 days.')) return;
    try {
      await call(`posts?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
      storeDraft(Number(id), null);
      dirty = false;
      await closeEditor();
      note(current?.status === 'published' ? 'Moved to the trash. Publish posts to take it off the site.' : 'Moved to the trash');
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
    $('#cms-save-publish').textContent = live && current?.status === 'published' ? 'Save and update site' : (future ? 'Save and schedule' : 'Save and publish');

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
    if (file && current?.address) {
      address.innerHTML = `<a href="${escapeHtml(current.address)}" target="_blank" rel="noopener">${escapeHtml(current.address)}</a>`;
    } else {
      const sample = `${slugify(payload.title) || 'title'}-${(payload.published_at || new Date().toISOString()).slice(0, 16).replace('T', '-').replace(/:/g, '').replace(/-(\d{4})$/, '-$1')}`;
      address.textContent = `Gets its address when it first goes live: ${postsBase()}posts/${sample}.html`;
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
    $('#cms-snippet-title').textContent = payload.seo_title || payload.title || 'Title';
    $('#cms-snippet-url').textContent = current?.address || `${postsBase()}posts/…`;
    $('#cms-snippet-desc').textContent = payload.seo_description || payload.excerpt || 'Add an excerpt or a meta description to choose what search engines show here.';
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
  }

  // ---------------------------------------------------------------- revisions

  const revisionList = $('#cms-revisions');
  async function loadRevisions() {
    const id = Number($('#cms-post-id').value || 0);
    revisions = [];
    $('#cms-revisions-box').hidden = !id;
    if (!id) return;
    try {
      revisions = (await call(`posts/revisions?id=${id}`)).revisions || [];
    } catch {
      revisions = [];
    }
    $('#cms-revisions-count').textContent = revisions.length ? `(${revisions.length})` : '';
    revisionList.innerHTML = revisions.length
      ? revisions.map((rev, i) => `<li><button type="button" class="cms-revisions__item" data-rev="${i}"><strong>${escapeHtml(formatWhen(rev.saved_at))}</strong><span class="muted">${escapeHtml(rev.saved_by || '')}${rev.saved_by ? ' · ' : ''}${escapeHtml(rev.title || '')}</span></button></li>`).join('')
      : '<li class="muted">No earlier versions yet. Each save keeps the one before it.</li>';
  }

  const revisionModal = $('#cms-revision-modal');
  let openRevision = null;
  revisionList?.addEventListener('click', (event) => {
    const item = event.target.closest('[data-rev]');
    if (!item) return;
    openRevision = revisions[Number(item.dataset.rev)] || null;
    if (!openRevision) return;
    $('#cms-revision-title').textContent = `Version from ${formatWhen(openRevision.saved_at)}${openRevision.saved_by ? ` by ${openRevision.saved_by}` : ''}`;
    $('#cms-revision-body').innerHTML = revisionDiff(openRevision, formPayload());
    revisionModal.hidden = false;
  });
  $('#cms-revision-close')?.addEventListener('click', () => { revisionModal.hidden = true; });
  revisionModal?.addEventListener('click', (event) => {
    if (event.target === revisionModal) revisionModal.hidden = true;
  });
  $('#cms-revision-restore')?.addEventListener('click', () => {
    if (!openRevision) return;
    // Content comes back; the status, date and pin stay as they are now.
    const keep = formPayload();
    fillPost({
      ...current,
      ...openRevision,
      id: current?.id,
      status: keep.status,
      published_at: keep.published_at,
      pinned: keep.pinned,
      body_editor: openRevision.body_editor ?? openRevision.body_html,
      featured_preview: openRevision.featured_image === current?.featured_image ? current?.featured_preview : '',
    });
    revisionModal.hidden = true;
    autosave();
    note('That version is in the editor. Save to keep it.');
  });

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
    if (!window.confirm('Delete this source?')) return;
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
      const item = await pickImage();
      if (item) body.insertImages([item], range);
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
    if (revisionModal && !revisionModal.hidden) revisionModal.hidden = true;
    else if (previewModal && !previewModal.hidden) previewModal.hidden = true;
  });

  call('me').then((data) => {
    me = data || {};
    setAdmin(me.role === 'admin');
    if (me.role === 'admin') design = wireDesign(root, call, note, editors);
    return loadPosts().then(() => {
      // A reload on #post-12 or #new-post opens that post again.
      const match = window.location.hash.match(/^#(?:post-(\d+)|new-post)$/);
      if (match) openEditor(match[1] ? Number(match[1]) : 0);
      return me.role === 'admin' ? loadSources() : null;
    });
  }).catch((error) => note(error.message || 'CMS failed to load', true));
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

const REVISION_LABELS = [
  ['title', 'Title'], ['slug', 'Slug'], ['excerpt', 'Excerpt'], ['featured_image', 'Featured image'],
  ['categories', 'Categories'], ['tags', 'Tags'], ['series', 'Series'], ['author_name', 'Author'], ['author_url', 'Author link'],
  ['seo_title', 'SEO title'], ['seo_description', 'Meta description'], ['og_image', 'Social image'], ['canonical_url', 'Canonical URL'], ['robots', 'Search engines'],
];

// What changed between a saved version and the editor now: the fields that differ and the
// body text, word by word.
function revisionDiff(rev, now) {
  const flat = (value) => (Array.isArray(value) ? value.join(', ') : String(value ?? '')).trim();
  const rows = [];
  REVISION_LABELS.forEach(([field, label]) => {
    let before = flat(rev[field]);
    let after = flat(field === 'categories' || field === 'tags' ? splitList(now[field]) : now[field]);
    // The server fills these from the title, excerpt and image when they are left empty.
    if (field === 'seo_title' && before === flat(rev.title)) before = '';
    if (field === 'seo_description' && before === flat(rev.excerpt)) before = '';
    if (field === 'og_image' && before === flat(rev.featured_image)) before = '';
    if (field === 'robots') { before = before || 'index,follow'; after = after || 'index,follow'; }
    if (before !== after) rows.push(`<tr><th>${escapeHtml(label)}</th><td>${diffWords(before, after)}</td></tr>`);
  });
  const imgs = (html) => (String(html || '').match(/<img\b/gi) || []).length;
  const beforeText = htmlText(rev.body_html);
  const afterText = htmlText(now.body_html);
  const imageNote = imgs(rev.body_html) !== imgs(now.body_html)
    ? `<p class="muted">Images in the body: ${imgs(rev.body_html)} then, ${imgs(now.body_html)} now.</p>` : '';
  const bodyHtml = beforeText === afterText
    ? `<p class="muted">The text of the body is the same${imageNote ? '' : '.'}</p>${imageNote}`
    : `${imageNote}<div class="cms-diff">${diffWords(beforeText, afterText)}</div>`;
  return (rows.length ? `<table class="cms-revision__fields"><tbody>${rows.join('')}</tbody></table>` : '<p class="muted">The title and settings are the same as now.</p>')
    + `<h4>Body</h4>${bodyHtml}`;
}

// A word-level diff: common words plain, removed ones in <del>, added ones in <ins>.
function diffWords(before, after) {
  const a = String(before).split(/(\s+)/).filter((t) => t !== '');
  const b = String(after).split(/(\s+)/).filter((t) => t !== '');
  let start = 0;
  while (start < a.length && start < b.length && a[start] === b[start]) start += 1;
  let endA = a.length;
  let endB = b.length;
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) { endA -= 1; endB -= 1; }
  const midA = a.slice(start, endA);
  const midB = b.slice(start, endB);
  const out = [escapeHtml(a.slice(0, start).join(''))];
  const del = (tokens) => (tokens.length ? `<del>${escapeHtml(tokens.join(''))}</del>` : '');
  const ins = (tokens) => (tokens.length ? `<ins>${escapeHtml(tokens.join(''))}</ins>` : '');
  if (midA.length * midB.length > 2500000) {
    // Too long to compare word by word: show the changed stretch as removed, then added.
    out.push(del(midA), ins(midB));
  } else {
    const n = midA.length;
    const m = midB.length;
    const table = Array.from({ length: n + 1 }, () => new Uint32Array(m + 1));
    for (let i = n - 1; i >= 0; i -= 1) {
      for (let j = m - 1; j >= 0; j -= 1) {
        table[i][j] = midA[i] === midB[j] ? table[i + 1][j + 1] + 1 : Math.max(table[i + 1][j], table[i][j + 1]);
      }
    }
    let i = 0;
    let j = 0;
    let removed = [];
    let added = [];
    const flush = () => { out.push(del(removed), ins(added)); removed = []; added = []; };
    while (i < n || j < m) {
      if (i < n && j < m && midA[i] === midB[j]) {
        flush();
        out.push(escapeHtml(midA[i]));
        i += 1;
        j += 1;
      } else if (j < m && (i === n || table[i][j + 1] >= table[i + 1][j])) {
        added.push(midB[j]);
        j += 1;
      } else {
        removed.push(midA[i]);
        i += 1;
      }
    }
    flush();
  }
  out.push(escapeHtml(a.slice(endA).join('')));
  return out.join('').replace(/\n/g, '<br>') || '<span class="muted">(empty)</span>';
}

function formatDay(value) {
  const date = new Date(String(value || '').replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) return String(value || '');
  return date.toLocaleDateString(undefined, { dateStyle: 'medium' });
}

function wireDesign(root, call, note, editors) {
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
    if (cm || typeof window.CodeMirror !== 'function') return;
    if (editors && !editors.visualEditorsEnabled()) return;
    const details = root.querySelector('#cms-design-code');
    if (!details.open) return;
    const host = root.querySelector('#cms-design-editor');
    textarea.hidden = true;
    cm = window.CodeMirror(host, { value: textarea.value, mode: MODES[lang], lineNumbers: true, lineWrapping: true });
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

  const selectKind = (next) => {
    kind = next;
    root.querySelectorAll('#cms-design-kind button').forEach((button) => {
      button.classList.toggle('is-active', button.dataset.kind === kind);
    });
    help.textContent = HELP[kind];
    root.querySelector('#cms-design-post-field').hidden = kind !== 'post';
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
    if (!window.confirm(`Replace the ${label} template with the default? Your code changes to it are lost.`)) return;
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

// Sneeze's own editor helpers, the same module instance the studio uses, so the
// "visual editors" setting applies here too. Null when the studio has none.
async function loadEditors() {
  const script = Array.from(document.querySelectorAll('script[type="module"][src]'))
    .find((el) => /\/js\/admin\.js(?:[?#]|$)/.test(el.getAttribute('src') || ''));
  if (!script) return null;
  try {
    const mod = await import(new URL('editors.js', script.src).href);
    return typeof mod.visualEditorsEnabled === 'function' && typeof mod.mountCodeEditor === 'function' ? mod : null;
  } catch {
    return null;
  }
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
    if (editors && typeof editors.normalizeQuillHtml === 'function') return editors.normalizeQuillHtml(clean);
    return emptyHtml(clean) ? '' : clean.trim();
  };

  if (settingOn && typeof window.Quill === 'function' && host) {
    const mount = document.createElement('div');
    host.appendChild(mount);
    const quill = new window.Quill(mount, {
      theme: 'snow',
      placeholder: 'Write the post here…',
      modules: {
        toolbar: { container: QUILL_TOOLBAR, handlers: { image: () => pick() } },
        uploader: { mimetypes: IMAGE_TYPES, handler: (range, files) => upload(files, range) },
      },
    });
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
