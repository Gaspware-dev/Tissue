export default function boot(sneeze) {
  const workspace = document.getElementById('cms-workspace');
  if (workspace && workspace.dataset.booted !== '1') {
    workspace.dataset.booted = '1';
    wireWorkspace(sneeze, workspace);
  }
  const bind = document.getElementById('cms-bind');
  if (bind && bind.dataset.booted !== '1') {
    bind.dataset.booted = '1';
    wireBind(sneeze, bind);
  }
}

function wireWorkspace(sneeze, root) {
  const status = root.querySelector('#cms-status');
  const posts = [];
  let sources = [];
  let mediaPick = null;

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

  root.querySelector('#cms-tabs')?.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cms-tab]');
    if (!button || button.hidden) return;
    root.querySelectorAll('#cms-tabs button').forEach((item) => {
      item.classList.toggle('is-active', item === button);
    });
    root.querySelectorAll('.cms-panel').forEach((panel) => {
      panel.classList.toggle('is-active', panel.id === `cms-panel-${button.dataset.cmsTab}`);
    });
  });

  const setAdmin = (isAdmin) => {
    root.querySelectorAll('[data-cms-admin]').forEach((el) => {
      el.hidden = !isAdmin;
    });
  };

  const renderPosts = () => {
    const list = root.querySelector('#cms-post-list');
    if (!list) return;
    list.innerHTML = '';
    posts.forEach((post) => {
      const li = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'event';
      button.innerHTML = `<div class="event__details"><h3>${escapeHtml(post.title)}</h3><p>${escapeHtml(post.status)} · ${escapeHtml(post.slug)}</p></div>`;
      button.addEventListener('click', () => fillPost(post));
      li.appendChild(button);
      list.appendChild(li);
    });
  };

  const fillPost = (post) => {
    root.querySelector('#cms-post-id').value = post.id || '';
    root.querySelector('#cms-post-title').value = post.title || '';
    root.querySelector('#cms-post-slug').value = post.slug || '';
    root.querySelector('#cms-post-status').value = post.status || 'draft';
    root.querySelector('#cms-post-markdown').value = post.body_markdown || '';
    root.querySelector('#cms-post-excerpt').value = post.excerpt || '';
    root.querySelector('#cms-post-featured').value = post.featured_image || '';
    root.querySelector('#cms-post-author-name').value = post.author_name || '';
    root.querySelector('#cms-post-author-url').value = post.author_url || '';
    root.querySelector('#cms-post-categories').value = (post.categories || []).join(', ');
    root.querySelector('#cms-post-tags').value = (post.tags || []).join(', ');
    root.querySelector('#cms-post-published-at').value = post.published_at || '';
    root.querySelector('#cms-post-seo-title').value = post.seo_title || '';
    root.querySelector('#cms-post-seo-description').value = post.seo_description || '';
    root.querySelector('#cms-post-og-image').value = post.og_image || '';
    root.querySelector('#cms-post-canonical').value = post.canonical_url || '';
    root.querySelector('#cms-post-robots').value = post.robots || 'index,follow';
    const preview = root.querySelector('#cms-post-preview');
    if (preview) preview.innerHTML = post.body_html || '';
  };

  const blankPost = () => {
    fillPost({
      status: 'draft',
      robots: 'index,follow',
      categories: [],
      tags: [],
    });
    const preview = root.querySelector('#cms-post-preview');
    if (preview) preview.innerHTML = '<p class="muted">Nothing to preview.</p>';
  };

  const loadPosts = async () => {
    const data = await call('posts');
    posts.splice(0, posts.length, ...(data.posts || []));
    renderPosts();
  };

  const renderSources = () => {
    const list = root.querySelector('#cms-source-list');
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
    const remote = root.querySelector('#cms-source-remote');
    const remove = root.querySelector('#cms-source-delete');
    if (remote) remote.hidden = builtin;
    if (remove) remove.hidden = builtin;
  };

  const selectSource = async (source) => {
    root.querySelector('#cms-source-id').value = source.id;
    root.querySelector('#cms-source-name').value = source.name || '';
    const builtin = source.adapter === 'builtin_posts';
    showRemoteFields(builtin);
    root.querySelector('#cms-source-url').value = source.config?.url || '';
    root.querySelector('#cms-source-list-path').value = source.config?.list_path || '';
    root.querySelector('#cms-source-id-path').value = source.config?.id_path || 'id';
    root.querySelector('#cms-source-mapping').value = JSON.stringify(source.config?.mapping || {}, null, 2);
    const detail = await call(`sources?id=${encodeURIComponent(source.id)}`);
    const entries = detail.entries || [];
    root.querySelector('#cms-entries').textContent = JSON.stringify(entries, null, 2);
  };

  const loadSources = async () => {
    const data = await call('sources');
    sources = data.sources || [];
    renderSources();
  };

  let previewTimer = 0;
  root.querySelector('#cms-post-markdown')?.addEventListener('input', () => {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(async () => {
      const markdown = root.querySelector('#cms-post-markdown').value || '';
      const preview = root.querySelector('#cms-post-preview');
      if (!preview) return;
      if (!markdown.trim()) {
        preview.innerHTML = '<p class="muted">Nothing to preview.</p>';
        return;
      }
      try {
        const data = await call('markdown', { method: 'POST', body: JSON.stringify({ markdown }) });
        preview.innerHTML = data.html || '';
      } catch {
        preview.innerHTML = '<p class="muted">Preview unavailable.</p>';
      }
    }, 320);
  });

  root.querySelector('#cms-new-post')?.addEventListener('click', blankPost);

  root.querySelector('#cms-post-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = root.querySelector('#cms-post-id').value;
    const payload = {
      title: root.querySelector('#cms-post-title').value,
      slug: root.querySelector('#cms-post-slug').value,
      status: root.querySelector('#cms-post-status').value,
      body_markdown: root.querySelector('#cms-post-markdown').value,
      excerpt: root.querySelector('#cms-post-excerpt').value,
      featured_image: root.querySelector('#cms-post-featured').value,
      author_name: root.querySelector('#cms-post-author-name').value,
      author_url: root.querySelector('#cms-post-author-url').value,
      categories: root.querySelector('#cms-post-categories').value,
      tags: root.querySelector('#cms-post-tags').value,
      published_at: root.querySelector('#cms-post-published-at').value || null,
      seo_title: root.querySelector('#cms-post-seo-title').value,
      seo_description: root.querySelector('#cms-post-seo-description').value,
      og_image: root.querySelector('#cms-post-og-image').value,
      canonical_url: root.querySelector('#cms-post-canonical').value,
      robots: root.querySelector('#cms-post-robots').value,
    };
    if (id) payload.id = Number(id);
    try {
      const data = await call('posts', { method: 'POST', body: JSON.stringify(payload) });
      fillPost(data.post);
      await loadPosts();
      note('Post saved');
    } catch (error) {
      note(error.message || 'Save failed', true);
    }
  });

  root.querySelector('#cms-delete-post')?.addEventListener('click', async () => {
    const id = root.querySelector('#cms-post-id').value;
    if (!id) return;
    if (!window.confirm('Delete this post?')) return;
    try {
      await call(`posts?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
      blankPost();
      await loadPosts();
      note('Post deleted');
    } catch (error) {
      note(error.message || 'Delete failed', true);
    }
  });

  root.querySelector('#cms-publish-posts')?.addEventListener('click', async () => {
    try {
      const data = await call('posts/publish', { method: 'POST', body: '{}' });
      note(`Published ${data.posts?.length || 0} posts`);
    } catch (error) {
      note(error.message || 'Publish failed', true);
    }
  });

  root.querySelector('#cms-source-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = root.querySelector('#cms-source-id').value;
    const builtin = root.querySelector('#cms-source-remote')?.hidden;
    let mapping = {};
    if (!builtin) {
      const raw = root.querySelector('#cms-source-mapping').value.trim();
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
      name: root.querySelector('#cms-source-name').value,
      config: builtin ? {} : {
        url: root.querySelector('#cms-source-url').value,
        list_path: root.querySelector('#cms-source-list-path').value,
        id_path: root.querySelector('#cms-source-id-path').value || 'id',
        mapping,
      },
    };
    if (id) payload.id = Number(id);
    try {
      const data = await call('sources', { method: 'POST', body: JSON.stringify(payload) });
      root.querySelector('#cms-source-id').value = data.source.id;
      await loadSources();
      note('Source saved');
    } catch (error) {
      note(error.message || 'Save failed', true);
    }
  });

  root.querySelector('#cms-source-sync')?.addEventListener('click', async () => {
    const id = root.querySelector('#cms-source-id').value;
    if (!id) {
      note('Save a source first', true);
      return;
    }
    try {
      const data = await call('sources/sync', { method: 'POST', body: JSON.stringify({ id: Number(id) }) });
      root.querySelector('#cms-entries').textContent = JSON.stringify(data.entries || [], null, 2);
      note(`Synced ${data.fetched} entries, applied to ${data.applied} blocks`);
    } catch (error) {
      note(error.message || 'Sync failed', true);
    }
  });

  root.querySelector('#cms-source-delete')?.addEventListener('click', async () => {
    const id = root.querySelector('#cms-source-id').value;
    if (!id) return;
    if (!window.confirm('Delete this source?')) return;
    try {
      await call(`sources?id=${encodeURIComponent(id)}`, { method: 'DELETE' });
      root.querySelector('#cms-source-form').reset();
      root.querySelector('#cms-source-id').value = '';
      root.querySelector('#cms-entries').textContent = 'No source selected.';
      showRemoteFields(false);
      await loadSources();
      note('Source deleted');
    } catch (error) {
      note(error.message || 'Delete failed', true);
    }
  });

  const closeMedia = () => {
    const modal = root.querySelector('#cms-media');
    if (modal) modal.hidden = true;
    mediaPick = null;
  };

  root.querySelector('#cms-media-close')?.addEventListener('click', closeMedia);

  root.querySelector('#cms-pick-featured')?.addEventListener('click', async () => {
    mediaPick = (url) => {
      root.querySelector('#cms-post-featured').value = url;
    };
    const modal = root.querySelector('#cms-media');
    const list = root.querySelector('#cms-media-list');
    if (!modal || !list) return;
    list.innerHTML = '';
    modal.hidden = false;
    try {
      const data = await call('media');
      const items = data.media || [];
      if (!items.length) {
        list.innerHTML = '<li><p class="muted">No media yet.</p></li>';
        return;
      }
      items.forEach((item) => {
        const url = item.path || item.url || item.src || '';
        const li = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'event';
        button.textContent = item.filename || item.name || url || 'File';
        button.addEventListener('click', () => {
          if (mediaPick) mediaPick(url);
          closeMedia();
        });
        li.appendChild(button);
        list.appendChild(li);
      });
    } catch (error) {
      list.innerHTML = `<li><p class="muted">${escapeHtml(error.message || 'Media unavailable')}</p></li>`;
    }
  });

  blankPost();
  call('me').then((me) => {
    setAdmin(me.role === 'admin');
    return loadPosts().then(() => (me.role === 'admin' ? loadSources() : null));
  }).catch((error) => note(error.message || 'CMS failed to load', true));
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
