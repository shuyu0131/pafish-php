// Post-only layout. Move existing controls so the editor, uploads and form keep their state.
window.pafishPostComposer = function (els, data, validate, dirty) {
  "use strict";
  const form = els.form;
  const find = selector => form.querySelector(selector);
  const phone = window.matchMedia("(max-width: 767px)");
  const t = window.pafishT;
  const heading = find("h1");
  const originalHeading = heading.textContent;
  const publish = find(".admin-publish-primary");
  const publishLabel = publish.textContent;
  const published = data.initial.status === "PUBLISHED";
  const back = find(".post-back");
  const preview = find("[data-post-preview]");
  const next = find("[data-post-next]");
  const settings = find("[data-post-settings]");
  const footer = find(".post-writing-foot");
  let count = null;
  const side = find(".admin-editor-side");
  const controls = find(".admin-settings-card");
  const extra = find(".admin-editor-extra");
  const fields = Array.from(form.querySelectorAll(".admin-editor-fields"));
  const time = els.scheduledAt.closest(".admin-field");
  const password = els.password.closest(".admin-field");
  controls.after(extra);
  const originalPositions = [time, password, ...fields].map(node => {
    const anchor = document.createComment("Post field");
    node.before(anchor);
    return () => anchor.after(node);
  });
  const warning = document.createElement("p");
  warning.className = "admin-field-hint post-schedule-warning";
  warning.textContent = t("js.post_schedule_warning");
  time.append(warning);
  let returnTo = null;
  let writingScroll = 0;

  function syncReview() {
    const scheduled = els.scheduledAt.value;
    const protectedPost = els.password.value.trim() || (data.hasPassword && !els.removePassword?.checked);
    find("[data-post-access]").textContent = t(protectedPost ? "js.post_password" : "js.post_public");
    find("[data-post-time]").textContent = scheduled ? scheduled.replace("T", " ") : publishLabel;
    warning.hidden = !scheduled || !published;
    if (!publish.disabled) {
      publish.dataset.save = scheduled ? "schedule" : "publish";
      publish.textContent = scheduled ? t("js.post_schedule") : publishLabel;
    }
  }

  function show(step) {
    const writing = step === "write";
    const menu = find(".admin-editor-more");
    if (menu) menu.open = false;
    if (!writing) {
      writingScroll = window.scrollY;
      returnTo = step === "review" ? next : settings;
      find("[data-post-title]").textContent = els.title.value.trim();
      syncReview();
    }
    form.dataset.step = step;
    heading.textContent = writing ? originalHeading : t(step === "settings" ? "js.post_editor_settings"
      : published ? "js.post_editor_update" : "js.post_editor_review");
    els.errorBox.hidden = true;
    back.setAttribute("href", writing ? data.listUrl : "#postForm");
    window.scrollTo(0, writing ? writingScroll : 0);
    (writing ? returnTo : back)?.focus({preventScroll: true});
  }

  function layout() {
    if (phone.matches) {
      side.append(...fields);
      controls.prepend(time, password);
    } else {
      originalPositions.forEach(restore => restore());
      heading.textContent = originalHeading;
      back.href = data.listUrl;
    }
    form.dataset.step = "write";
    positionCount();
    extra.classList.toggle("card", !phone.matches);
    syncReview();
  }

  // Mobile browsers may resize only the visual viewport when the keyboard opens.
  function fitViewport() {
    const viewport = window.visualViewport;
    if (!viewport || viewport.scale !== 1) return;
    form.classList.toggle("post-short", viewport.height < 480);
    form.style.setProperty("--post-viewport", Math.round(viewport.height) + "px");
  }
  window.visualViewport?.addEventListener("resize", fitViewport);
  fitViewport();

  next.addEventListener("click", () => { if (validate()) show("review"); });
  settings.addEventListener("click", () => show("settings"));
  find("[data-post-done]").addEventListener("click", () => show("write"));
  back.addEventListener("click", event => {
    if (form.dataset.step !== "write") {
      event.preventDefault();
      show("write");
    } else if (dirty() || els.scheduledAt.value !== data.scheduledAt) {
      event.preventDefault();
      const message = t("js.post_editor_leave");
      const decision = window.pafishConfirm ? window.pafishConfirm(message) : window.confirm(message);
      Promise.resolve(decision).then(leave => { if (leave) window.location.assign(data.listUrl); });
    }
  });
  [els.password, els.removePassword, els.scheduledAt].forEach(input => {
    if (!input) return;
    input.addEventListener("input", syncReview);
    input.addEventListener("change", syncReview);
  });
  phone.addEventListener("change", layout);
  layout();

  // Third-party adapters keep their own toolbar. Only augment the built-in Markdown editor.
  function positionCount() {
    if (!count) return;
    if (phone.matches) footer.prepend(count);
    else find("#markdownMount .admin-markdown-status")?.append(count);
  }

  function connectToolbar() {
    const root = find("#markdownMount .admin-markdown-editor");
    preview.hidden = !root;
    if (root?.querySelector(".post-more-tools")) return;
    count?.remove();
    count = root?.querySelector(".admin-markdown-count");
    if (!root) return;
    positionCount();
    const toolbar = root.querySelector(".admin-markdown-toolbar");
    const more = document.createElement("button");
    more.type = "button";
    more.className = "post-phone admin-markdown-tool post-more-tools";
    more.setAttribute("aria-label", t("js.post_format_more"));
    more.title = t("js.post_format_more");
    more.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg>';
    toolbar.append(more);
    function expand(open) {
      toolbar.classList.toggle("post-expanded", open);
      more.setAttribute("aria-expanded", String(open));
    }
    expand(false);
    more.addEventListener("mousedown", event => event.preventDefault());
    more.addEventListener("click", () => expand(!toolbar.classList.contains("post-expanded")));
    toolbar.addEventListener("keydown", event => {
      if (event.key === "Escape" && toolbar.classList.contains("post-expanded")) {
        expand(false);
        more.focus();
      }
    });
    toolbar.addEventListener("click", event => {
      if (event.target.closest("button:not(.post-more-tools)")) expand(false);
    });
    root.querySelector(".admin-markdown-source").addEventListener("pointerdown", () => expand(false));
    function syncPreview() {
      preview.textContent = t(root.classList.contains("is-preview") ? "common.edit" : "js.preview");
    }
    syncPreview();
    preview.onclick = () => {
      const mode = root.classList.contains("is-preview") ? "edit" : "preview";
      root.querySelector('[data-editor-mode="' + mode + '"]').click();
      syncPreview();
    };
    root.querySelector(".admin-markdown-view-group").addEventListener("click", syncPreview);
  }
  window.addEventListener("pafish:editor-ready", connectToolbar);
  connectToolbar();

  return {
    syncReview,
    revealError(field) {
      if (field !== 'title' && field !== 'content') {
        const bounds = els.errorBox.getBoundingClientRect();
        if (bounds.top < 60 || bounds.bottom > innerHeight) window.pafishToast(els.errorBox.textContent, 'error');
        return;
      }
      if (phone.matches && form.dataset.step !== 'write') {
        show('write');
        els.errorBox.hidden = false;
      }
      if (field === 'title') els.title.focus({preventScroll: true});
      else {
        find('.admin-markdown-editor.is-preview [data-editor-mode="edit"]')?.click();
        if (window.__pafishEditor) window.__pafishEditor.focus();
        else els.content.focus({preventScroll: true});
      }
      const bounds = els.errorBox.getBoundingClientRect();
      if (bounds.top < 60 || bounds.bottom > innerHeight) els.errorBox.scrollIntoView({block: 'start'});
    }
  };
};
