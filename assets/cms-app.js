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
  const posts = [];
  let sources = [];
  let mediaPick = null;
  let body = null;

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

  root.querySelector('#cms-tabs')?.addEventListener('click', (event) => {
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

  const renderPosts = () => {
    const list = root.querySelector('#cms-post-list');
    if (!list) return;
    list.innerHTML = '';
    posts.forEach((post) => {
      const li = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'event';
      const state = post.scheduled ? `Scheduled for ${formatWhen(post.published_at)}` : post.status;
      button.innerHTML = `<div class="event__details"><h3>${escapeHtml(post.title)}</h3><p>${escapeHtml(state)} · ${escapeHtml(post.slug)}</p></div>`;
      button.addEventListener('click', () => openPost(post));
      li.appendChild(button);
      list.appendChild(li);
    });
  };

  const fillPost = (post) => {
    root.querySelector('#cms-post-id').value = post.id || '';
    root.querySelector('#cms-post-title').value = post.title || '';
    root.querySelector('#cms-post-slug').value = post.slug || '';
    root.querySelector('#cms-post-status').value = post.status || 'draft';
    body.set(post.body_editor ?? post.body_html ?? '');
    root.querySelector('#cms-post-excerpt').value = post.excerpt || '';
    root.querySelector('#cms-post-featured').value = post.featured_image || '';
    root.querySelector('#cms-post-author-name').value = post.author_name || '';
    root.querySelector('#cms-post-author-url').value = post.author_url || '';
    root.querySelector('#cms-post-categories').value = (post.categories || []).join(', ');
    root.querySelector('#cms-post-tags').value = (post.tags || []).join(', ');
    root.querySelector('#cms-post-published-at').value = toLocalInput(post.published_at);
    root.querySelector('#cms-post-seo-title').value = post.seo_title || '';
    root.querySelector('#cms-post-seo-description').value = post.seo_description || '';
    root.querySelector('#cms-post-og-image').value = post.og_image || '';
    root.querySelector('#cms-post-canonical').value = post.canonical_url || '';
    root.querySelector('#cms-post-robots').value = post.robots || 'index,follow';
    updateScheduleNote();
  };

  // The list leaves out the body, so load the post with images the editor can show.
  const openPost = async (post) => {
    try {
      const data = await call(`posts?id=${encodeURIComponent(post.id)}`);
      fillPost(data.post || post);
    } catch (error) {
      note(error.message || 'Could not open the post', true);
    }
  };

  const scheduleNote = root.querySelector('#cms-post-schedule-note');
  const updateScheduleNote = () => {
    if (!scheduleNote) return;
    const value = root.querySelector('#cms-post-published-at').value;
    const status = root.querySelector('#cms-post-status').value;
    const when = value ? new Date(value) : null;
    if (when && !Number.isNaN(when.getTime()) && when.getTime() > Date.now()) {
      scheduleNote.textContent = status === 'published'
        ? `Scheduled. The post goes live at ${formatWhen(value)} if a cron job runs Sneeze, otherwise the next time someone uses the studio after that.`
        : 'This date is in the future. Set the status to Published to schedule the post.';
    } else {
      scheduleNote.textContent = 'Leave empty to use the time you publish. Pick a future time to schedule the post.';
    }
  };
  root.querySelector('#cms-post-published-at')?.addEventListener('input', updateScheduleNote);
  root.querySelector('#cms-post-status')?.addEventListener('change', updateScheduleNote);

  const blankPost = () => {
    fillPost({
      status: 'draft',
      robots: 'index,follow',
      categories: [],
      tags: [],
    });
  };

  const loadFound = async () => {
    const box = root.querySelector('#cms-found');
    const list = root.querySelector('#cms-found-list');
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
    renderPosts();
    loadFound().catch(() => {});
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
    if (!builtin) refreshMapping();
  };

  // The field mapping is JSON, so it gets the studio's code editor.
  const mappingArea = root.querySelector('#cms-source-mapping');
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
    root.querySelector('#cms-source-id').value = source.id;
    root.querySelector('#cms-source-name').value = source.name || '';
    const builtin = source.adapter === 'builtin_posts';
    showRemoteFields(builtin);
    root.querySelector('#cms-source-url').value = source.config?.url || '';
    root.querySelector('#cms-source-list-path').value = source.config?.list_path || '';
    root.querySelector('#cms-source-id-path').value = source.config?.id_path || 'id';
    setMapping(JSON.stringify(source.config?.mapping || {}, null, 2));
    const detail = await call(`sources?id=${encodeURIComponent(source.id)}`);
    const entries = detail.entries || [];
    root.querySelector('#cms-entries').textContent = JSON.stringify(entries, null, 2);
  };

  const loadSources = async () => {
    const data = await call('sources');
    sources = data.sources || [];
    renderSources();
  };

  root.querySelector('#cms-new-post')?.addEventListener('click', blankPost);

  const formPayload = () => {
    const id = root.querySelector('#cms-post-id').value;
    const payload = {
      title: root.querySelector('#cms-post-title').value,
      slug: root.querySelector('#cms-post-slug').value,
      status: root.querySelector('#cms-post-status').value,
      body_html: body.get(),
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
    return payload;
  };

  root.querySelector('#cms-post-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const payload = formPayload();
    try {
      const data = await call('posts', { method: 'POST', body: JSON.stringify(payload) });
      fillPost(data.post);
      await loadPosts();
      note(data.post.scheduled ? `Post saved and scheduled for ${formatWhen(data.post.published_at)}` : 'Post saved');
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
      loadFound().catch(() => {});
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
      setMapping('');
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

  // The studio library picker (Plugin API 3). Falls back to the plugin's own list.
  const legacyPick = () => new Promise((resolve) => {
    mediaPick = resolve;
    const modal = root.querySelector('#cms-media');
    const list = root.querySelector('#cms-media-list');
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
  });

  const wirePick = (buttonId, inputId) => {
    root.querySelector(buttonId)?.addEventListener('click', async () => {
      try {
        const item = await pickImage();
        if (item) root.querySelector(inputId).value = mediaPath(item);
      } catch (error) {
        note(error.message || 'Media unavailable', true);
      }
    });
  };
  wirePick('#cms-pick-featured', '#cms-post-featured');
  wirePick('#cms-pick-og', '#cms-post-og-image');

  const featuredFile = root.querySelector('#cms-upload-featured-file');
  root.querySelector('#cms-upload-featured')?.addEventListener('click', () => featuredFile?.click());
  featuredFile?.addEventListener('change', async () => {
    try {
      const [item] = await uploadImages(featuredFile.files);
      if (item) root.querySelector('#cms-post-featured').value = mediaPath(item);
    } catch (error) {
      note(error.message || 'Upload failed', true);
    } finally {
      featuredFile.value = '';
    }
  });

  root.querySelector('#cms-insert-image')?.addEventListener('click', insertFromLibrary);
  const bodyFile = root.querySelector('#cms-upload-image-file');
  root.querySelector('#cms-upload-image')?.addEventListener('click', () => {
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
  const previewModal = root.querySelector('#cms-post-preview-modal');
  const previewFrame = root.querySelector('#cms-preview-frame');
  root.querySelector('#cms-preview-close')?.addEventListener('click', () => {
    if (previewModal) previewModal.hidden = true;
  });
  previewModal?.addEventListener('click', (event) => {
    if (event.target === previewModal) previewModal.hidden = true;
  });
  root.querySelector('#cms-preview-post')?.addEventListener('click', async () => {
    try {
      const data = await call('posts/preview', { method: 'POST', body: JSON.stringify(formPayload()) });
      if (previewFrame) previewFrame.srcdoc = data.html || '';
      if (previewModal) previewModal.hidden = false;
    } catch (error) {
      note(error.message || 'Preview failed', true);
    }
  });

  blankPost();
  call('me').then((me) => {
    setAdmin(me.role === 'admin');
    if (me.role === 'admin') design = wireDesign(root, call, note, editors);
    return loadPosts().then(() => (me.role === 'admin' ? loadSources() : null));
  }).catch((error) => note(error.message || 'CMS failed to load', true));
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
function createBodyEditor(root, editors, { pick, upload }) {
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
