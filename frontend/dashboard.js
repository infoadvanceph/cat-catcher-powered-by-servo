/* Comment drafts and editable friend mentions. */
(() => {
  const drafts = new Map();
  const pending = new Set();
  const searches = new WeakMap();
  const composing = new WeakSet();
  let menuNumber = 0;

  const inputFor = form =>
    form?.querySelector("[data-comment-input]");

  const keyFor = form =>
    `${form.closest("#profilePostDetailContent")
      ? "profile"
      : "feed"}:${form.dataset.p}`;

  const emptyDraft = () => ({
    value: "",
    replyId: "",
    replyName: "",
    initialized: false,
    autoUsername: "",
    revision: 0,
    start: 0,
    end: 0
  });

  const stateFor = form => {
    const key = keyFor(form);
    if (!drafts.has(key)) drafts.set(key, emptyDraft());
    return drafts.get(key);
  };

  const escape = value =>
    String(value ?? "").replace(/[&<>"']/g, c => ({
      "&": "&amp;",
      "<": "&lt;",
      ">": "&gt;",
      '"': "&quot;",
      "'": "&#039;"
    }[c]));

  function remember(form) {
    const input = inputFor(form);
    const state = stateFor(form);
    if (!input) return state;

    if (
      state.value !== input.value ||
      state.replyId !== (form.dataset.reply || "")
    ) state.revision++;

    state.value = input.value;
    state.replyId = form.dataset.reply || "";
    state.replyName = form.dataset.replyName || "";
    state.start = input.selectionStart ?? input.value.length;
    state.end = input.selectionEnd ?? state.start;
    return state;
  }

  function hide(input) {
    const search = searches.get(input);
    if (search) {
      clearTimeout(search.timer);
      search.version++;
    }

    const menu = input
      ?.closest(".comment-input-wrap")
      ?.querySelector(".comment-mention-menu");

    if (menu) {
      menu.hidden = true;
      menu.innerHTML = "";
    }

    input?.setAttribute("aria-expanded", "false");
    input?.removeAttribute("aria-activedescendant");
  }

  function replyLabel(form) {
    const box = form.querySelector(".replying");
    const state = stateFor(form);
    if (!box) return;

    box.hidden = !state.replyId;
    box.innerHTML = state.replyId
      ? `Replying to <b>${escape(state.replyName)}</b>
         <button type="button" data-a="cancel"
           data-p="${escape(form.dataset.p)}">Cancel</button>`
      : "";
  }

  function configure(form) {
    const input = inputFor(form);
    if (!input) return;

    form.setAttribute("autocomplete", "off");
    input.setAttribute("autocomplete", "off");
    input.setAttribute("autocorrect", "off");
    input.setAttribute("autocapitalize", "off");
    input.setAttribute("spellcheck", "false");
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-expanded", "false");

    const wrap = input.closest(".comment-input-wrap");
    let menu = wrap.querySelector(".comment-mention-menu");

    if (!menu) {
      menu = document.createElement("div");
      menu.id = `fp-comment-mentions-${++menuNumber}`;
      menu.className = "comment-mention-menu";
      menu.setAttribute("role", "listbox");
      menu.setAttribute("aria-label", "Friends to mention");
      menu.hidden = true;
      wrap.append(menu);
    }

    input.setAttribute("aria-controls", menu.id);

    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = pending.has(keyFor(form));
  }

  function replace(root, html) {
    if (!root) return false;

    const forms = [...root.querySelectorAll(".comment-form")];
    if (forms.some(form => composing.has(inputFor(form)))) {
      return false;
    }

    const focused = document.activeElement;
    let focusKey = null;

    for (const form of forms) {
      remember(form);
      if (inputFor(form) === focused) focusKey = keyFor(form);
      hide(inputFor(form));
    }

    root.innerHTML = html;

    for (const form of root.querySelectorAll(".comment-form")) {
      configure(form);

      const state = stateFor(form);
      const input = inputFor(form);

      input.value = state.value;
      form.dataset.reply = state.replyId;
      form.dataset.replyName = state.replyName;
      replyLabel(form);

      if (keyFor(form) === focusKey) {
        const start = state.start;
        const end = state.end;

        input.focus({ preventScroll: true });
        input.setSelectionRange(start, end);
        state.start = start;
        state.end = end;
      }
    }

    return true;
  }

  async function autoMention(form, target, isReply = false) {
    if (!form || !target?.id) return;

    let state = remember(form);
    if (!isReply && (state.initialized || state.value)) return;

    state.initialized = true;

    if (isReply) {
      if (
        state.autoUsername &&
        state.value.startsWith(`@${state.autoUsername} `)
      ) {
        state.value = state.value.slice(
          state.autoUsername.length + 2
        );
      }

      state.replyId = target.commentId;
      state.replyName = target.name || "";
      state.autoUsername = "";
      state.revision++;

      form.dataset.reply = state.replyId;
      form.dataset.replyName = state.replyName;
      inputFor(form).value = state.value;
      replyLabel(form);
    }

    inputFor(form)?.focus();
    if (target.id === session?.id) return;

    const key = keyFor(form);
    const revision = state.revision;

    try {
      const result = await api("public_profile", {
        query: `id=${encodeURIComponent(target.id)}`
      });

      const username = result.user?.username;
      state = drafts.get(key);

      if (
        !username ||
        !state ||
        state.revision !== revision
      ) return;

      state.value = `@${username} ${state.value}`;
      state.autoUsername = username;
      state.revision++;
      state.start = state.end = state.value.length;

      for (const current of document.querySelectorAll(".comment-form")) {
        if (keyFor(current) !== key) continue;

        inputFor(current).value = state.value;

        if (document.activeElement === inputFor(current)) {
          inputFor(current).setSelectionRange(
            state.start,
            state.end
          );
        }
      }
    } catch {
      // Preserve the draft if the username lookup fails.
    }
  }

  function tokenAt(input) {
    const caret = input.selectionStart ?? input.value.length;
    const match = input.value.slice(0, caret).match(
      /(^|[^\p{L}\p{N}_.@-])@([A-Za-z0-9_.-]*)$/u
    );

    if (!match) return null;

    const suffix = input.value
      .slice(caret)
      .match(/^[A-Za-z0-9_.-]*/)[0];

    return {
      start: caret - match[2].length - 1,
      end: caret + suffix.length,
      query: match[2]
    };
  }

  function choose(input, username) {
    const token = tokenAt(input);
    if (!token) return;

    const after = input.value.slice(token.end);
    const inserted = `@${username}${after.startsWith(" ") ? "" : " "}`;

    input.value =
      input.value.slice(0, token.start) + inserted + after;

    const caret = token.start + inserted.length;
    input.focus();
    input.setSelectionRange(caret, caret);

    remember(input.closest(".comment-form")).initialized = true;
    hide(input);
  }

  function suggestions(input) {
    hide(input);

    const token = tokenAt(input);
    if (!token || composing.has(input)) return;

    let search = searches.get(input);

    if (!search) {
      search = { version: 0, timer: null };
      searches.set(input, search);
    }

    const version = ++search.version;
    const value = input.value;
    const caret = input.selectionStart;

    search.timer = setTimeout(async () => {
      try {
        const result = await api("users", {
          query:
            `friends_only=1&q=${encodeURIComponent(token.query)}`
        });

        if (
          search.version !== version ||
          !input.isConnected ||
          document.activeElement !== input ||
          input.value !== value ||
          input.selectionStart !== caret
        ) return;

        const users = Array.isArray(result.users)
          ? result.users
          : [];

        const menu = input
          .closest(".comment-input-wrap")
          .querySelector(".comment-mention-menu");

        if (!users.length) return;

        menu.innerHTML = users.map((user, i) => `
          <button type="button" role="option" tabindex="-1"
            aria-selected="${i === 0}"
            id="${menu.id}-${i}"
            data-mention-username="${escape(user.username)}"
            class="comment-mention-option ${i === 0 ? "selected" : ""}">
            <span class="mention-person-avatar">
              ${avatarHtml(user.avatar || "")}
            </span>
            <span>
              <strong>${escape(user.name)}</strong>
              <small>@${escape(user.username)}${
                user.role === "admin" ? " · Administrator" : ""
              }</small>
            </span>
          </button>
        `).join("");

        menu.hidden = false;
        input.setAttribute("aria-expanded", "true");
        input.setAttribute(
          "aria-activedescendant",
          `${menu.id}-0`
        );
      } catch {
        hide(input);
      }
    }, 180);
  }

  function cancel(form) {
    const state = remember(form);

    state.replyId = "";
    state.replyName = "";
    state.revision++;

    form.dataset.reply = "";
    form.dataset.replyName = "";
    replyLabel(form);
    inputFor(form)?.focus();
  }

  function beginSubmit(form) {
    const key = keyFor(form);
    if (pending.has(key)) return null;

    const state = remember(form);
    if (!state.value.trim()) return null;

    pending.add(key);
    hide(inputFor(form));

    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;

    return {
      key,
      revision: state.revision,
      text: state.value.trim(),
      replyTo: state.replyId || null
    };
  }

  function finishSubmit(ticket, success) {
    pending.delete(ticket.key);

    for (const form of document.querySelectorAll(".comment-form")) {
      if (keyFor(form) === ticket.key) remember(form);
    }

    const state = drafts.get(ticket.key);

    if (success && state?.revision === ticket.revision) {
      drafts.set(ticket.key, {
        ...emptyDraft(),
        initialized: true
      });
    }

    for (const form of document.querySelectorAll(".comment-form")) {
      if (keyFor(form) !== ticket.key) continue;

      const current = stateFor(form);
      inputFor(form).value = current.value;
      form.dataset.reply = current.replyId;
      form.dataset.replyName = current.replyName;
      replyLabel(form);

      const button = form.querySelector('button[type="submit"]');
      if (button) button.disabled = false;
    }
  }

  function renderText(text, mentions = [], postId = "") {
    text = String(text || "");

    const lookup = new Map(
      mentions.map(user => [user.username.toLowerCase(), user])
    );

    const pattern =
      /(?<![\p{L}\p{N}_.@-])@([A-Za-z0-9_.-]+)(?![\p{L}\p{N}_.@-])/gu;

    let output = "";
    let previous = 0;

    for (const match of text.matchAll(pattern)) {
      output += escape(text.slice(previous, match.index));

      const word = match[1];
      const trimmed = word.replace(/\.+$/, "");
      const user =
        lookup.get(word.toLowerCase()) ||
        lookup.get(trimmed.toLowerCase());

      if (user) {
        const label =
          word.toLowerCase() === user.username.toLowerCase()
            ? word
            : trimmed;

        output +=
          `<button type="button" class="comment-user-mention"
            data-a="profile" data-p="${escape(postId)}"
            data-user="${escape(user.id)}">${
              escape("@" + label)
            }</button>${escape(word.slice(label.length))}`;
      } else {
        output += escape(match[0]);
      }

      previous = match.index + match[0].length;
    }

    return output + escape(text.slice(previous));
  }

  function setup() {
    document.addEventListener("input", event => {
      const input = event.target.closest("[data-comment-input]");
      if (!input) return;

      remember(input.closest(".comment-form")).initialized = true;
      if (!event.isComposing) suggestions(input);
    });

    document.addEventListener("focusin", event => {
      const input = event.target.closest("[data-comment-input]");
      if (!input) return;

      const form = input.closest(".comment-form");
      configure(form);

      const post = data.posts.find(
        post => post.id === form.dataset.p
      );

      if (post) {
        autoMention(form, {
          id: post.authorId,
          name: post.authorName
        });
      }
    });

    document.addEventListener("compositionstart", event => {
      if (event.target.matches("[data-comment-input]")) {
        composing.add(event.target);
      }
    });

    document.addEventListener("compositionend", event => {
      if (!event.target.matches("[data-comment-input]")) return;

      composing.delete(event.target);
      remember(event.target.closest(".comment-form"));
      suggestions(event.target);
    });

    document.addEventListener("keydown", event => {
      const input = event.target.closest("[data-comment-input]");
      if (!input || event.isComposing) return;

      const menu = input
        .closest(".comment-input-wrap")
        .querySelector(".comment-mention-menu");

      if (!menu || menu.hidden) return;

      const buttons = [
        ...menu.querySelectorAll("[data-mention-username]")
      ];

      if (!buttons.length) return;

      let selected = buttons.findIndex(
        button => button.classList.contains("selected")
      );

      if (event.key === "Escape") {
        event.preventDefault();
        hide(input);
        return;
      }

      if (event.key === "Enter") {
        event.preventDefault();
        choose(
          input,
          buttons[Math.max(0, selected)].dataset.mentionUsername
        );
        return;
      }

      if (!["ArrowUp", "ArrowDown"].includes(event.key)) return;

      event.preventDefault();
      selected = (
        selected +
        (event.key === "ArrowDown" ? 1 : -1) +
        buttons.length
      ) % buttons.length;

      buttons.forEach((button, i) => {
        button.classList.toggle("selected", i === selected);
        button.setAttribute(
          "aria-selected",
          String(i === selected)
        );
      });

      input.setAttribute(
        "aria-activedescendant",
        buttons[selected].id
      );
    });

    document.addEventListener("pointerdown", event => {
      if (event.target.closest("[data-mention-username]")) {
        event.preventDefault();
      }
    });

    document.addEventListener("click", event => {
      const option = event.target.closest("[data-mention-username]");

      if (option) {
        choose(
          option.closest(".comment-input-wrap")
            .querySelector("[data-comment-input]"),
          option.dataset.mentionUsername
        );
      } else if (!event.target.closest(".comment-input-wrap")) {
        document.querySelectorAll("[data-comment-input]")
          .forEach(hide);
      }
    });

    document.addEventListener("focusout", event => {
      if (event.target.matches("[data-comment-input]")) {
        hide(event.target);
      }
    });
  }

  window.FinderPawsComments = {
    replace,
    autoMention,
    cancel,
    beginSubmit,
    finishSubmit,
    renderText,
    setup
  };
})();

const API_URL = FinderPawsPaths.api;
const SESSION_KEY = "finderPawsExistingSession";

let session = readSession();
let data = { posts: [] };
let busy = false;

let editingPostId = null;
let editingPostImages = [];

let expandedCommentPosts = new Set();
let expandedReplyThreads = new Set();

function readSession() {
  try { return JSON.parse(localStorage.getItem(SESSION_KEY) || "null"); }
  catch { return null; }
}
function saveSession(value) {
  if (value) localStorage.setItem(SESSION_KEY, JSON.stringify(value));
  else localStorage.removeItem(SESSION_KEY);
}
function esc(v = "") {
  return String(v).replace(/[&<>"']/g, c => ({
    "&":"&amp;", "<":"&lt;", ">":"&gt;", "\"":"&quot;", "'":"&#039;"
  }[c]));
}
function ago(ts) {
  const t = new Date(ts).getTime();
  if (!Number.isFinite(t)) return "Just now";
  const s = Math.max(0, Math.floor((Date.now() - t) / 1000));
  if (s < 60) return "Just now";
  const m = Math.floor(s / 60);
  if (m < 60) return `${m} minute${m === 1 ? "" : "s"} ago`;
  const h = Math.floor(m / 60);
  if (h < 24) return `${h} hour${h === 1 ? "" : "s"} ago`;
  const d = Math.floor(h / 24);
  return `${d} day${d === 1 ? "" : "s"} ago`;
}
function countComments(comments = []) {
  return comments.reduce((n, c) => n + 1 + countComments(c.replies || []), 0);
}
function findComment(comments = [], wanted) {
  for (const c of comments) {
    if (c.id === wanted) return c;
    const nested = findComment(c.replies || [], wanted);
    if (nested) return nested;
  }
  return null;
}
function toast(message) {
  const t = document.getElementById("toast");
  if (!t) return;
  t.textContent = message;
  t.classList.add("show");
  clearTimeout(t._timer);
  t._timer = setTimeout(() => t.classList.remove("show"), 2200);
}
function setButtonBusy(button, value) {
  if (!button) return;
  button.disabled = value;
  button.dataset.originalText ??= button.textContent;
  button.dataset.originalHtml ??= button.innerHTML;
  if (value) button.textContent = "Please wait...";
  else button.innerHTML = button.dataset.originalHtml;
}

async function api(action, options = {}) {
  const url = `${API_URL}?action=${encodeURIComponent(action)}${options.query ? `&${options.query}` : ""}`;
  const headers = { "Content-Type": "application/json", ...(options.headers || {}) };
  const currentSession = readSession();
  if (currentSession?.token && currentSession.token !== session?.token) {
    // A login in another tab replaced this tab's in-memory account.
    window.location.reload();
    throw new Error("Your login changed in another tab. Reloading the dashboard.");
  }
  const requestToken = session?.token || "";
  if (requestToken) headers.Authorization = `Bearer ${requestToken}`;

  let response;
  try {
    response = await fetch(url, {
      method: options.method || "GET",
      cache: "no-store",
      headers,
      body: options.body === undefined ? undefined : JSON.stringify(options.body)
    });
  } catch (networkError) {
    throw new Error(
      "Cannot connect to the FinderPaws PHP backend. Start PHP with `php -S localhost:8000` from the project folder, then open http://localhost:8000."
    );
  }

  let payload = {};
  try { payload = await response.json(); } catch {
    throw new Error(`The API did not return JSON (HTTP ${response.status}). Open the project through PHP and check backend/php.index.php.`);
  }
  if (!response.ok) {
    if (response.status === 401 && action !== "login") {
      const latest = readSession();
      // A delayed failure from an older token must never erase a newer login.
      if (latest?.token && latest.token !== requestToken) {
        window.location.reload();
      } else {
        saveSession(null);
        session = null;
        const knownReasons = ["AUTH_HEADER_MISSING", "AUTH_HEADER_INVALID", "AUTH_SESSION_INVALID"];
        const reason = knownReasons.includes(payload.errorCode) ? payload.errorCode : "AUTH_SESSION_INVALID";
        window.location.replace(`${FinderPawsPaths.login}?reason=${reason}`);
      }
      const error = new Error(payload.error || "Please log in again.");
      error.status = 401;
      throw error;
    }
    throw new Error(payload.error || `Request failed (${response.status})`);
  }
  return payload;
}

async function loadPosts(showError = true) {
  try {
    const result = await api("posts");

    data.posts = Array.isArray(result.posts)
      ? result.posts
      : [];

    render();

    // Kapag may bukas na post mula sa profile,
    // i-refresh din ito pagkatapos ng like/comment/reply.
    const profilePostOverlay =
      document.getElementById("profilePostOverlay");

    const openedProfilePost =
      document.querySelector(
        "#profilePostDetailContent .post[data-post-id]"
      );

    if (
      profilePostOverlay &&
      !profilePostOverlay.classList.contains("hidden") &&
      openedProfilePost
    ) {
      openProfilePostDetail(
        openedProfilePost.dataset.postId
      );
    }

  } catch (error) {
    if (showError) {
      toast(`Unable to load posts: ${error.message}`);
    }
  }
}


function applySessionUI() {
  document.body.classList.toggle("logged-in", !!session);

  const logout = document.getElementById("logoutBtn");

  if (!session) {
    if (logout) logout.hidden = true;

    document.querySelectorAll(".admin-only").forEach(e => {
      e.hidden = true;
      e.style.display = "none";
    });

    return;
  }

  ["topUserName","sideUserName"].forEach(id => {
  const e = document.getElementById(id);
  if (e) e.textContent = session.name;
});
  const locationEl = document.getElementById("sideLocation");
  const contactEl = document.getElementById("sideContact");

  if (locationEl) {
    locationEl.innerHTML = fpIcon("location-dot") + " " + esc(session.location || "No location");
  }
  if (contactEl) {
    contactEl.innerHTML = fpIcon("phone") + " " + esc(session.contactNumber || "No contact number");
  }
  ["topAvatar", "sideAvatar"].forEach(id => {
    const element = document.getElementById(id);
    if (element) element.innerHTML = avatarHtml(session.avatar);
  });
  const role = document.getElementById("sideUserRole");
  if (role) role.textContent = session.role === "admin" ? "Administrator" : "Member";
  const badge = document.getElementById("roleBadge");
  if (badge) {
    badge.textContent = (session.role || "user").toUpperCase();
    badge.className = `role-badge ${session.role === "admin" ? "admin" : ""}`;
  }
  if (logout) logout.hidden = false;
  document.querySelectorAll(".admin-only").forEach(e => {
    const isAdmin = session.role === "admin";
    e.hidden = !isAdmin;
    e.style.display = isAdmin ? "" : "none";
  });
}
function avatarHtml(avatar = "") {
  if (typeof avatar === "string" && avatar.startsWith("data:image/")) {
    return `
      <img
        src="${esc(avatar)}"
        alt="Profile picture"
        class="user-avatar-image"
      >
    `;
  }

  return fpIcon("cat");
}
function getPostImages(post = {}) {
  if (Array.isArray(post.images)) {
    return post.images.filter(Boolean);
  }

  return post.image ? [post.image] : [];
}

function postImagesHtml(post) {
  const images = getPostImages(post);

  if (!images.length) return "";

  return `
    <div class="post-image-grid">
      ${images.map(image => `
        <img
          src="${esc(image)}"
          alt="Post image"
          loading="lazy"
        >
      `).join("")}
    </div>
  `;
}

function renderPostImagePreview(images = []) {
  const wrapper = document.getElementById("imagePreview");
  const list = document.getElementById("postImagePreviewList");
  const name = document.getElementById("selectedImageName");

  if (!wrapper || !list) return;

  list.innerHTML = images.map(image => `
    <img src="${esc(image)}" alt="Selected post image">
  `).join("");

  wrapper.classList.toggle("hidden", images.length === 0);

  if (name) {
    name.textContent = images.length
      ? `${images.length} photo${images.length === 1 ? "" : "s"} selected`
      : "";
  }
}

function filesToDataUrls(files = []) {
  return Promise.all(
    files.map(file => new Promise((resolve, reject) => {
      const reader = new FileReader();

      reader.onload = () => resolve(reader.result);
      reader.onerror = () =>
        reject(new Error("Unable to read one of the selected photos."));

      reader.readAsDataURL(file);
    }))
  );
}
function renderEditPostImagePreview() {
  const wrapper = document.getElementById("editPostImagePreview");
  const list = document.getElementById("editPostImagePreviewList");

  if (!wrapper || !list) return;

  list.innerHTML = editingPostImages.map(image => `
    <img
      src="${esc(image)}"
      alt="Post image preview"
    >
  `).join("");

  wrapper.classList.toggle(
    "hidden",
    editingPostImages.length === 0
  );
}
function commentItemHtml(c, postId, isReply = false) {
  const liked = (c.likes || []).includes(session.id);
  const editable = c.authorId === session.id || session.role === "admin";
  return `<div
    class="comment ${isReply ? "nested" : ""}"
    data-comment-id="${esc(c.id)}"
  >
    <div class="comment-row">
      <div class="avatar">${avatarHtml(c.avatar || "")}</div>
      <div class="comment-content">
        <div class="comment-bubble">
          ${c.replyToUserName ? `<div class="reply-target">${fpIcon("reply")} Replying to <b>@${esc(c.replyToUserName)}</b></div>` : ""}
          <b>${esc(c.authorName)}</b>
          <p>${FinderPawsComments.renderText(
            c.text,
            c.mentionedUsers || [],
            postId
          )}</p>
        </div>
        <div class="comment-meta">
          <small>${ago(c.createdAt)}${c.edited ? " · Edited" : ""}</small>
          <div class="comment-controls">
            <button class="${liked ? "is-liked" : ""}" aria-pressed="${liked}" aria-label="${liked ? "Unlike comment" : "Like comment"}" data-a="clike" data-p="${postId}" data-c="${c.id}">${fpIcon("heart", liked ? "solid" : "regular")} ${c.likes?.length || 0}</button>
            <button data-a="reply" data-p="${postId}" data-c="${c.id}">${fpIcon("reply")} Reply</button>
            ${editable ? `<button data-a="cedit" data-p="${postId}" data-c="${c.id}">Edit</button><button class="danger" data-a="cdel" data-p="${postId}" data-c="${c.id}">Delete</button>` : ""}
          </div>
        </div>
      </div>
    </div>
  </div>`;
}

// Render every reply in one fixed-width thread column.  Replies still keep
// their replyToUserName/@mention, but they are NOT nested horizontally.
function flattenReplies(replies, output = []) {
  for (const reply of (replies || [])) {
    output.push(reply);
    flattenReplies(reply.replies || [], output);
  }
  return output;
}

function commentHtml(c, postId) {
  const replies = flattenReplies(c.replies || []);

  const isRepliesOpen =
    expandedReplyThreads.has(c.id);

  return `
    <div class="comment-thread">

      ${commentItemHtml(c, postId, false)}

      ${replies.length
        ? `
          <button
            type="button"
            class="view-replies-btn"
            data-a="toggle-replies"
            data-p="${postId}"
            data-c="${c.id}"
          >
            ${
              isRepliesOpen
                ? "Hide replies"
                : `View ${replies.length} ${replies.length === 1 ? "reply" : "replies"}`
            }
          </button>

          <div class="comment-replies ${isRepliesOpen ? "" : "hidden"}">

            ${replies
              .map(r => commentItemHtml(r, postId, true))
              .join("")}

          </div>
        `
        : ""
      }

    </div>
  `;
}
function postHtml(p) {
  const liked = (p.likes || []).includes(session.id);
  const n = countComments(p.comments || []);

  const isCommentsOpen =
    expandedCommentPosts.has(p.id);

  const isOwner = p.authorId === session.id;
  const isAdmin = session.role === "admin";

  const canEdit = isOwner || isAdmin;
  const canDelete = isOwner || isAdmin;
  return `<article
    class="post card"
    data-post-id="${esc(p.id)}"
  >
    <div class="post-header">
      <button
        type="button"
        class="avatar profile-link"
        data-a="profile"
        data-p="${p.id}"
        data-user="${p.authorId}"
        title="View profile"
      >
        ${avatarHtml(p.avatar || "")}
      </button>

      <div class="post-author">
        <button
          type="button"
          class="post-author-profile profile-link"
          data-a="profile"
          data-p="${p.id}"
          data-user="${p.authorId}"
        >
          ${esc(p.authorName)}
        </button>

        <small>
          ${p.authorRole === "admin" ? "Administrator" : "Member"} ·
          ${ago(p.createdAt)}
          ${p.edited ? " · Edited" : ""}
        </small>
      </div>

      ${canEdit || canDelete ? `
  <div class="post-menu">
    ${canEdit
      ? `<button data-a="pedit" data-p="${p.id}">Edit</button>`
      : ""
    }

    ${canDelete
      ? `<button class="danger" data-a="pdel" data-p="${p.id}">Delete</button>`
      : ""
    }
  </div>
` : ""}
    </div>
    <div class="post-body">

      ${p.category
        ? `
          <span class="post-category-badge">
            ${esc(p.category).toUpperCase()}
          </span>
        `
        : ""
      }

      <p>${esc(p.text || "")}</p>

      ${postImagesHtml(p)}

    </div>
    <div class="post-stats"><span>${fpIcon("heart")} ${p.likes?.length || 0} Likes</span><span>${fpIcon("comment-dots")} ${n} Comments</span></div>
    <div class="post-actions">

      <button
        data-a="plike"
        class="${liked ? "is-liked" : ""}"
        aria-pressed="${liked}"
        data-p="${p.id}"
      >
        ${fpIcon("heart", liked ? "solid" : "regular")} ${liked ? "Liked" : "Like"}
      </button>

      <button
        data-a="toggle-comments"
        data-p="${p.id}"
      >
        ${fpIcon("comment-dots")} ${isCommentsOpen ? "Hide Comments" : "Comment"}
      </button>

    </div>

    <section class="comments-section ${isCommentsOpen ? "" : "hidden"}">

      <div class="comments-list">
        ${(p.comments || [])
          .map(c => commentHtml(c, p.id))
          .join("")}
      </div>

      <form
        class="comment-form"
        data-p="${p.id}"
        data-reply=""
      >

        <div class="avatar">
          ${avatarHtml(session.avatar || "")}
        </div>

        <div class="comment-input-wrap">

          <div
            class="replying"
            hidden
          ></div>

          <div class="comment-input">

            <input
              name="fp-comment-${esc(p.id)}"
              data-comment-input
              autocomplete="off"
              autocorrect="off"
              autocapitalize="off"
              spellcheck="false"
              aria-label="Comment; type @ to mention a friend"
              placeholder="Write a comment… @mention a friend"
              required
            >

            <button type="submit" aria-label="Send comment">
              ${fpIcon("paper-plane")}
            </button>

          </div>

        </div>

      </form>

    </section>
  </article>`;
}

function render() {
  const container = document.getElementById("postsContainer");
  if (!container || !session) return;
  const q = (document.getElementById("searchInput")?.value || "").toLowerCase().trim();
  const posts = [...data.posts]
    .filter(p =>
      !q ||
      (p.text || "").toLowerCase().includes(q) ||
      (p.authorName || "").toLowerCase().includes(q) ||
      (p.category || "").toLowerCase().includes(q)
    )
    .sort((a,b) => new Date(b.createdAt) - new Date(a.createdAt));
  FinderPawsComments.replace(
    container,
    posts.map(postHtml).join("")
  );
  document.getElementById("emptyState")?.classList.toggle("hidden", posts.length > 0);
  const pc = document.getElementById("adminPostCount");
  const cc = document.getElementById("adminCommentCount");
  if (pc) pc.textContent = data.posts.length;
  if (cc) cc.textContent = data.posts.reduce((n,p) => n + countComments(p.comments || []), 0);
}

function clearImage() {
  const input = document.getElementById("postImageInput");
  const preview = document.getElementById("imagePreview");
  const list = document.getElementById("postImagePreviewList");
  const name = document.getElementById("selectedImageName");

  if (input) input.value = "";
  if (list) list.innerHTML = "";
  if (preview) preview.classList.add("hidden");
  if (name) name.textContent = "";
}

async function createPost() {
  if (!session || busy) return;

  const textEl = document.getElementById("postText");
  const fileEl = document.getElementById("postImageInput");
  const button = document.getElementById("postBtn");
  const categoryEl = document.getElementById("postCategory");

  const text = textEl.value.trim();
  const category = categoryEl?.value || "";
  const files = [...fileEl.files];

  if (!category) {
    return toast("Please select a category.");
  }

  if (!text && files.length === 0) {
    return toast("Write something or select photos.");
  }

  if (files.length > 4) {
    return toast("You can upload up to 4 photos per post.");
  }

  for (const file of files) {
    if (!file.type.startsWith("image/")) {
      return toast("Please select image files only.");
    }

    if (file.size > 5 * 1024 * 1024) {
      return toast("Each photo must be 5 MB or smaller.");
    }
  }

  busy = true;
  setButtonBusy(button, true);

  try {
    const images = await filesToDataUrls(files);

    await api("posts", {
      method: "POST",
      body: {
        text,
        category,
        images,
        image: images[0] || ""
      }
    });

    textEl.value = "";
    if (categoryEl) {
      categoryEl.value = "";
    }
    clearImage();

    await loadPosts(false);

    // Isara ang Create Post popup
    document
      .getElementById("postComposerOverlay")
      ?.classList.add("hidden");

    // Ibalik ang scrolling pagkatapos mag-post
    document.body.style.overflow = "";

    toast("Post published.");

  } catch (error) {
    toast(`Post failed: ${error.message}`);

  } finally {
    busy = false;
    setButtonBusy(button, false);
  }
}

async function updateProfile(profile) {

  const result = await api("profile", {
    method: "PUT",
    body: profile
  });

  session = {
    ...session,
    ...result.user
  };

  saveSession(session);

  applySessionUI();

  return result;
}

/* =========================
   PUBLIC PROFILE POST CARD
   ========================= */

function publicProfilePostHtml(post) {

  const images =
    getPostImages(post);

  const comments =
    countComments(post.comments || []);

  return `
    <article class="public-profile-post">

      <div class="public-profile-post-header">
        <small>
          ${ago(post.createdAt)}
          ${post.edited ? " · Edited" : ""}
        </small>
      </div>

      ${post.text
        ? `
          <p class="public-profile-post-text">${esc(post.text.trim())}</p>
        `
        : ""
      }

      ${images.length
        ? `
          <div class="public-profile-post-images">

            ${images.map(image => `
              <img
                src="${esc(image)}"
                alt="Post image"
              >
            `).join("")}

          </div>
        `
        : ""
      }

      <div class="public-profile-post-stats">

        <button
          type="button"
          class="public-profile-post-stat-btn"
          data-profile-post="${esc(post.id)}"
        >
          ${fpIcon("heart")} ${post.likes?.length || 0} Likes
        </button>

        <button
          type="button"
          class="public-profile-post-stat-btn"
          data-profile-post="${esc(post.id)}"
          data-open-comments="true"
        >
          ${fpIcon("comment-dots")} ${comments} Comments
        </button>

      </div>

    </article>
  `;
}

function openProfilePostDetail(postId) {
  if (!postId || !session) return;

  const post = data.posts.find(
    item => item.id === postId
  );

  if (!post) {
    return toast("Post not found.");
  }

  const container =
    document.getElementById("profilePostDetailContent");

  if (!container) return;

  // Gamitin ang same full post layout ng main dashboard
  FinderPawsComments.replace(container, postHtml(post));

  document
    .getElementById("profilePostOverlay")
    ?.classList.remove("hidden");
}

async function openPublicProfile(userId) {
  if (!userId || !session) return;

  try {
    const result = await api("public_profile", {
      query: `id=${encodeURIComponent(userId)}`
    });

    const user = result.user;
    const posts = Array.isArray(result.posts)
      ? result.posts
      : [];

    if (!user) {
      return toast("User profile not found.");
    }

    const avatar =
      document.getElementById("publicProfileAvatar");

    if (avatar) {
      avatar.innerHTML = avatarHtml(
        user.avatar || ""
      );
    }

    const name =
      document.getElementById("publicProfileName");

    if (name) {
      name.textContent = user.name || "User";
    }

    const username =
      document.getElementById("publicProfileUsername");

    if (username) {
      username.textContent =
        `@${user.username || "user"}`;
    }

    const role =
      document.getElementById("publicProfileRole");

    if (role) {
      role.textContent =
        user.role === "admin"
          ? "Administrator"
          : "Member";
    }

    const location =
      document.getElementById("publicProfileLocation");

    if (location) {
      location.innerHTML = fpIcon("location-dot") + " " + esc(user.location || "No location");
    }

    // =========================
    // FRIENDSHIP STATUS
    // =========================

    const friendResult = await api("friends", {
      query: `user_id=${encodeURIComponent(user.id)}`
    });

    const friendStatus =
      friendResult.status || "none";

    const friendship =
      friendResult.friendship || null;

    const friendButton =
      document.getElementById("publicProfileFriendBtn");

    const acceptButton =
      document.getElementById("publicProfileAcceptBtn");

    const declineButton =
      document.getElementById("publicProfileDeclineBtn");

    const messageButton =
      document.getElementById("publicProfileMessageBtn");

    // Reset muna lahat.
    friendButton?.classList.add("hidden");
    acceptButton?.classList.add("hidden");
    declineButton?.classList.add("hidden");
    messageButton?.classList.add("hidden");

    // Store target user id.
    if (friendButton) {
      friendButton.dataset.userId = user.id;
    }

    if (acceptButton) {
      acceptButton.dataset.userId = user.id;
    }

    if (declineButton) {
      declineButton.dataset.userId = user.id;
    }

    if (messageButton) {
      messageButton.dataset.userId = user.id;
    }

    // =========================
    // NO FRIENDSHIP YET
    // =========================
    if (friendStatus === "none") {

      if (friendButton) {
        fpSetIconLabel(friendButton, "user-plus", "Add Friend");
        friendButton.disabled = false;
        friendButton.classList.remove("hidden");
      }

    }

    // =========================
    // REQUEST SENT
    // =========================
    if (friendStatus === "pending_sent") {

      if (friendButton) {
        fpSetIconLabel(friendButton, "check", "Request Sent");
        friendButton.disabled = true;
        friendButton.classList.remove("hidden");
      }

    }

    // =========================
    // REQUEST RECEIVED
    // =========================
    if (friendStatus === "pending_received") {

      if (acceptButton) {
        acceptButton.dataset.friendshipId =
          friendship?.id || "";

        acceptButton.classList.remove("hidden");
      }

      if (declineButton) {
        declineButton.dataset.friendshipId =
          friendship?.id || "";

        declineButton.classList.remove("hidden");
      }

    }

    // =========================
    // ALREADY FRIENDS
    // =========================
    if (friendStatus === "friends") {

      if (friendButton) {
        fpSetIconLabel(friendButton, "user-check", "Friends");
        friendButton.disabled = true;
        friendButton.classList.remove("hidden");
      }

      if (messageButton) {
        messageButton.classList.remove("hidden");
      }

    }

    const count =
      document.getElementById("publicProfilePostCount");

    if (count) {
      count.textContent =
        `${posts.length} post${posts.length === 1 ? "" : "s"}`;
    }

    const postsContainer =
      document.getElementById("publicProfilePosts");

    const empty =
      document.getElementById("publicProfileEmpty");

    if (postsContainer) {
      postsContainer.innerHTML =
        posts.map(publicProfilePostHtml).join("");
    }

    if (empty) {
      empty.classList.toggle(
        "hidden",
        posts.length > 0
      );
    }

    document
      .getElementById("publicProfileOverlay")
      ?.classList.remove("hidden");

  } catch (error) {
    toast(`Unable to open profile: ${error.message}`);
  }
}
/* =========================
   NOTIFICATION SYSTEM
   ========================= */

async function loadNotifications(showError = false) {

  if (!session) return;

  // =========================
  // NOTIFICATIONS
  // =========================

  try {

    const result =
      await api("notifications");

    const notifications =
      Array.isArray(result.notifications)
        ? result.notifications
        : [];

    renderNotifications(notifications);

  } catch (error) {

    if (showError) {
      toast(
        `Unable to load notifications: ${error.message}`
      );
    }

  }

  // =========================
  // UNREAD PRIVATE MESSAGES
  // =========================

  try {

    const result =
      await api("messages");

    const unread =
      Number(result.unread) || 0;

    const messageBadge =
      document.getElementById("messageBadge");

    const sidebarMessageBadge =
      document.getElementById(
        "sidebarMessageBadge"
      );

    if (messageBadge) {

      messageBadge.textContent =
        unread > 99
          ? "99+"
          : unread;

      messageBadge.classList.toggle(
        "hidden",
        unread === 0
      );

    }

    if (sidebarMessageBadge) {

      sidebarMessageBadge.textContent =
        unread > 99
          ? "99+"
          : unread;

      sidebarMessageBadge.classList.toggle(
        "hidden",
        unread === 0
      );

    }

  } catch (error) {

    if (showError) {
      toast(
        `Unable to load message count: ${error.message}`
      );
    }

  }



// =========================
// PENDING FRIEND REQUESTS
// =========================

try {

  const friendResult =
    await api("friends");

  const requests =
    Array.isArray(friendResult.requests)
      ? friendResult.requests
      : [];

  const friendSummary =
    document.getElementById(
      "friendRequestSummary"
    );

  const friendSection =
    document.getElementById(
      "friendRequestSection"
    );

  const friendList =
    document.getElementById(
      "friendRequestList"
    );

  // =========================
  // REQUEST COUNT
  // =========================

  if (friendSummary) {

    fpSetIconLabel(friendSummary, "user-group", requests.length === 1
      ? "1 pending friend request" : `${requests.length} pending friend requests`);

  }

  // =========================
  // SHOW / HIDE SECTION
  // =========================

  if (friendSection) {

    friendSection.classList.toggle(
      "hidden",
      requests.length === 0
    );

  }

  // =========================
  // RENDER REQUESTS
  // =========================

  if (friendList) {

    friendList.innerHTML =
      requests.map(request => {

        const friendship =
          request.friendship || {};

        const user =
          request.user || {};

        return `
          <div
            class="friend-request-item"
            data-friendship-id="${esc(friendship.id || "")}"
          >

            <div class="friend-request-user">

              <div class="friend-request-avatar">
                ${avatarHtml(user.avatar || "")}
              </div>

              <div class="friend-request-info">

                <strong>
                  ${esc(user.name || "User")}
                </strong>

                <small>
                  @${esc(user.username || "user")}
                  ·
                  ${
                    user.role === "admin"
                      ? "Administrator"
                      : "Member"
                  }
                </small>

              </div>

            </div>

            <div class="friend-request-actions">

              <button
                type="button"
                class="friend-request-accept-btn"
                data-friend-request-action="accept"
                data-friendship-id="${esc(friendship.id || "")}"
              >
                ${fpIcon("check")} Accept
              </button>

              <button
                type="button"
                class="friend-request-decline-btn"
                data-friend-request-action="decline"
                data-friendship-id="${esc(friendship.id || "")}"
              >
                ${fpIcon("xmark")} Decline
              </button>

            </div>

          </div>
        `;

      }).join("");

  }

} catch (error) {

  if (showError) {

    console.error(
      "Unable to load friend requests:",
      error
    );

  }

}

}

function renderNotifications(notifications = []) {
  const list = document.getElementById("notificationList");
  const topBadge = document.getElementById("notificationBadge");
  const unreadCount = notifications.filter(n => !n.read).length;
  const summary = document.getElementById("notificationSummary");

  if (summary) {
    summary.textContent = unreadCount > 0
      ? `${unreadCount} unread notification${unreadCount === 1 ? "" : "s"}`
      : "All caught up";
  }
  if (topBadge) {
    topBadge.textContent = unreadCount > 99 ? "99+" : unreadCount;
    topBadge.classList.toggle("hidden", unreadCount === 0);
  }

  if (!list) return;

  if (notifications.length === 0) {
    list.innerHTML = `
      <div class="notification-empty">
        ${fpIcon("bell")} No notifications yet.
      </div>
    `;
    return;
  }

  list.innerHTML = notifications.map(notification => `
    <div
      class="notification-item ${notification.read ? "" : "unread"}"
      data-notification-id="${esc(notification.id)}"
      data-post-id="${esc(notification.postId || "")}"
      data-comment-id="${esc(notification.commentId || "")}"
      data-notification-type="${esc(notification.type || "")}"
      data-actor-id="${esc(notification.actorId || "")}"
    >
      <div class="notification-message">
        ${esc(notification.message || "New notification")}
      </div>

      <div class="notification-footer">
        <small class="notification-time">
          ${ago(notification.createdAt)}
        </small>

        <button
          type="button"
          class="notification-read-toggle"
          data-notification-toggle
          data-read-state="${notification.read ? "true" : "false"}"
        >
          ${notification.read ? "Mark as unread" : "Mark as read"}
        </button>
      </div>
    </div>
  `).join("");
}

async function setNotificationReadState(notificationId, readState) {
  if (!notificationId) return;

  try {
    await api("notifications", {
      method: "PUT",
      body: {
        id: notificationId,
        read: readState
      }
    });

    await loadNotifications(false);

  } catch (error) {
    toast(`Notification failed: ${error.message}`);
  }
}

async function markNotificationRead(notificationId) {
  await setNotificationReadState(notificationId, true);
}
async function markAllNotificationsRead() {
  try {
    await api("notifications", {
      method: "PUT",
      body: {
        all: true
      }
    });

    await loadNotifications(false);

  } catch (error) {
    toast(`Notification failed: ${error.message}`);
  }
}

async function goToNotificationTarget(postId, commentId = "") {
  if (!postId) {
    toast("This notification has no linked post.");
    return;
  }

  // Clear search para siguradong visible ang target post.
  const searchInput = document.getElementById("searchInput");

  if (searchInput) {
    searchInput.value = "";
  }

  // Refresh posts bago pumunta sa target.
  await loadPosts(false);

  // Isara notification panel.
  document
    .getElementById("notificationOverlay")
    ?.classList.add("hidden");

  let target = null;

  // Comment/reply/comment-like -> exact comment
  if (commentId) {
    target = document.querySelector(
      `[data-comment-id="${CSS.escape(commentId)}"]`
    );
  }

  // Post/new-post/post-like -> exact post
  if (!target) {
    target = document.querySelector(
      `[data-post-id="${CSS.escape(postId)}"]`
    );
  }

  if (!target) {
    toast("The linked post or comment is no longer available.");
    return;
  }

  target.scrollIntoView({
    behavior: "smooth",
    block: "center"
  });

  target.classList.add("notification-target-highlight");

  setTimeout(() => {
    target.classList.remove("notification-target-highlight");
  }, 2000);
}
function setupEvents() {
  const byId = id => document.getElementById(id);
  let selectedProfileImage = "";
  // =========================
  // CREATE POST POPUP
  // =========================

  const openPostComposer = () => {

    const overlay =
      byId("postComposerOverlay");

    if (!overlay) return;

    // Show current logged-in user
    const userName =
      byId("postComposerUserName");

    const avatar =
      byId("postComposerAvatar");

    if (userName) {
      userName.textContent =
        session?.name || "User";
    }

    if (avatar) {
      avatar.innerHTML =
        avatarHtml(
          session?.avatar || ""
        );
    }

    overlay.classList.remove("hidden");
    document.body.style.overflow = "hidden";

    // Focus agad sa post text
    setTimeout(() => {
      byId("postText")?.focus();
    }, 100);

  };


  const closePostComposer = () => {

    const postText =
      byId("postText");

    if (postText) {
      postText.value = "";
    }

    const postCategory =
      byId("postCategory");

    if (postCategory) {
      postCategory.value = "";
    }

    // Clear selected photos / preview
    clearImage();

    // Close popup
    byId("postComposerOverlay")
      ?.classList.add("hidden");
    document.body.style.overflow = "";

  };


  // CREATE POST BUTTON SA LEFT SIDEBAR
  byId("sidebarCreatePostBtn")
    ?.addEventListener(
      "click",
      openPostComposer
    );
    byId("sidebarMonitoringBtn")
      ?.addEventListener("click", () => {

        if (session?.role !== "admin") {
          return toast("Admin access only.");
        }

        window.location.href =
          "../monitoring/index.html";

      });
  
    // HOME BUTTON
byId("sidebarHomeBtn")
  ?.addEventListener(
    "click",
    () => {

      // Isara ang Messages
      byId("messageOverlay")
        ?.classList.add("hidden");

      // Isara at linisin ang Create Post
      const postOverlay =
        byId("postComposerOverlay");

      if (
        postOverlay &&
        !postOverlay.classList.contains("hidden")
      ) {
        closePostComposer();
      }

      // Ibalik ang scrolling
      document.body.style.overflow = "";

      // Balik sa taas ng dashboard
      window.scrollTo({
        top: 0,
        behavior: "smooth"
      });

    }
  );

  // X BUTTON
  byId("closePostComposerBtn")
    ?.addEventListener(
      "click",
      closePostComposer
    );


  // CLOSE KAPAG DARK BACKGROUND ANG PININDOT
  byId("postComposerOverlay")
    ?.addEventListener(
      "click",
      event => {

        if (
          event.target.id ===
          "postComposerOverlay"
        ) {

          closePostComposer();

        }

      }
    );

    // CLOSE CREATE POST GAMIT ANG ESC KEY
    document.addEventListener(
      "keydown",
      event => {

        if (event.key !== "Escape") {
          return;
        }

        const overlay =
          byId("postComposerOverlay");

        if (
          overlay &&
          !overlay.classList.contains("hidden")
        ) {

          closePostComposer();

        }

      }
    );


  // Open sariling full profile mula sa left sidebar
  const openOwnProfile = async () => {
    if (!session?.id) return;

    await openPublicProfile(session.id);
  };

  byId("sideAvatar")?.addEventListener("click", openOwnProfile);
  byId("sideUserName")?.addEventListener("click", openOwnProfile);
    // =========================
    // OPEN / CLOSE MESSAGES
    // =========================

    const openMessages = async () => {

      if (!session) return;

      const overlay =
        byId("messageOverlay");

      const list =
        byId("conversationList");

      const empty =
        byId("conversationEmpty");

      const searchInput =
        byId("messageSearchInput");

      overlay?.classList.remove("hidden");

      // Clear search kapag bagong bukas ang Messages.
      if (searchInput) {
        searchInput.value = "";
      }

      try {

        const result =
          await api("messages");

        const conversations =
          Array.isArray(result.conversations)
            ? result.conversations
            : [];

        if (!list) return;

        if (conversations.length === 0) {

          list.innerHTML = "";

          empty?.classList.remove("hidden");

          return;
        }

        empty?.classList.add("hidden");

        list.innerHTML =
          conversations.map(conversation => {

            const user =
              conversation.user || {};

            const lastMessage =
              conversation.lastMessage || {};

            const unread =
              Number(conversation.unread) || 0;

            const mine =
              lastMessage.senderId === session.id;

            return `
              <button
                type="button"
                class="message-user-result"
                data-message-user="${esc(user.id || "")}"
              >

                <div class="message-user-result-avatar">
                  ${avatarHtml(user.avatar || "")}
                </div>

                <div class="message-user-result-info">

                  <strong>
                    ${esc(user.name || "User")}
                  </strong>

                  <small>
                    ${mine ? "You: " : ""}
                    ${esc(lastMessage.text || "")}
                  </small>

                  <small>
                    ${ago(lastMessage.createdAt)}
                  </small>

                  </div>

                  ${unread > 0
                    ? `
                      <span class="conversation-unread-badge">
                        ${unread > 99 ? "99+" : unread}
                      </span>
                    `
                    : ""
                  }

                  </button>
            `;

          }).join("");

      } catch (error) {

        toast(
          `Unable to load conversations: ${error.message}`
        );

      }

    };

    byId("messageBtn")
      ?.addEventListener("click", openMessages);

    byId("sidebarMessageBtn")
      ?.addEventListener("click", openMessages);
    byId("newConversationBtn")
      ?.addEventListener("click", () => {

        const searchInput =
          byId("messageSearchInput");

        if (!searchInput) return;

        searchInput.value = "";
        searchInput.focus();

        searchInput.placeholder =
          "Type a name or username...";

      });


    // Close gamit ang X
    byId("closeMessagesBtn")
      ?.addEventListener("click", () => {

        byId("messageOverlay")
          ?.classList.add("hidden");

      });


    // Close kapag background ang pinindot
    byId("messageOverlay")
      ?.addEventListener("click", e => {

        if (e.target.id === "messageOverlay") {

          byId("messageOverlay")
            ?.classList.add("hidden");

        }

      });
    // =========================
    // SEARCH USERS FOR MESSAGE
    // =========================

    const searchMessageUsers = async query => {

      const list = byId("conversationList");
      const empty = byId("conversationEmpty");

      if (!list) return;

      const keyword = query.trim();

      if (!keyword) {

        await openMessages();

        return;
      }

      try {

        const result = await api("users", {
          query:
            `q=${encodeURIComponent(keyword)}&friends_only=1`
        });

        const users = Array.isArray(result.users)
          ? result.users
          : [];

        empty?.classList.add("hidden");

        if (users.length === 0) {
          list.innerHTML = `
            <div class="conversation-empty">
              <div>${fpIcon("magnifying-glass")}</div>
              <p>No matching users found.</p>
            </div>
          `;
          return;
        }

        list.innerHTML = users.map(user => `
          <button
            type="button"
            class="message-user-result"
            data-message-user="${esc(user.id)}"
          >
            <div class="message-user-result-avatar">
              ${avatarHtml(user.avatar || "")}
            </div>

            <div class="message-user-result-info">
              <strong>${esc(user.name || "User")}</strong>

              <small>
                @${esc(user.username || "user")}
                ·
                ${user.role === "admin"
                  ? "Administrator"
                  : "Member"}
              </small>
            </div>
          </button>
        `).join("");

      } catch (error) {

        list.innerHTML = `
          <div class="conversation-empty">
            <p>Unable to search users.</p>
          </div>
        `;

      }
    };


    byId("messageSearchInput")
      ?.addEventListener("input", e => {

        searchMessageUsers(e.target.value);

      });

    // =========================
    // DIRECT PRIVATE MESSAGES
    // =========================

    const loadDirectMessages = async userId => {

      const result = await api("messages", {
        query: `user_id=${encodeURIComponent(userId)}`
      });

      const messages =
        Array.isArray(result.messages)
          ? result.messages
          : [];

      const container =
        byId("chatMessages");

      if (!container) return;

      const distanceFromBottom =
        container.scrollHeight -
        container.scrollTop -
        container.clientHeight;

      const shouldAutoScroll =
        distanceFromBottom < 100;

      if (messages.length === 0) {

        container.innerHTML = `
          <div class="conversation-empty">
            <div>${fpIcon("comment-dots")}</div>
            <p>No messages yet. Start the conversation.</p>
          </div>
        `;

        return;
      }

      container.innerHTML = messages.map(message => {

        const mine =
          message.senderId === session.id;

        const unsent =
          message.unsent === true;

        return `
          <div
            class="chat-message ${mine ? "sent" : "received"} ${unsent ? "unsent" : ""}"
            data-message-id="${esc(message.id)}"
          >

            <div class="chat-message-bubble">${esc(message.text || "")}</div>

            <div class="chat-message-meta">

              <small>
                ${ago(message.createdAt)}
              </small>

              ${
                !unsent
                  ? `
                    <button
                      type="button"
                      class="message-delete-btn"
                      data-message-delete
                      data-message-id="${esc(message.id)}"
                    >
                      ${mine ? "Unsend" : "Delete"}
                    </button>
                  `
                  : ""
              }

            </div>

          </div>
        `;

      }).join("");

      if (shouldAutoScroll) {
        container.scrollTop =
          container.scrollHeight;
      }
    };


    // Click user from search results
    byId("conversationList")
      ?.addEventListener("click", async e => {

        const item =
          e.target.closest("[data-message-user]");

        if (!item || !session) return;

        const userId =
          item.dataset.messageUser;

        try {

          const result = await api("public_profile", {
            query: `id=${encodeURIComponent(userId)}`
          });

          const user = result.user;

          if (!user) {
            return toast("User not found.");
          }

          const activeChat =
            byId("activeChat");

          if (activeChat) {
            activeChat.dataset.userId = user.id;
          }

          const avatar =
            byId("chatUserAvatar");

          if (avatar) {
            avatar.innerHTML =
              avatarHtml(user.avatar || "");
          }

          const name =
            byId("chatUserName");

          if (name) {
            name.textContent =
              user.name || "User";
          }

          const role =
            byId("chatUserRole");

          if (role) {
            role.textContent =
              user.role === "admin"
                ? "Administrator"
                : "Member";
          }

          byId("chatEmptyState")
            ?.classList.add("hidden");

          activeChat
            ?.classList.remove("hidden");

          await loadDirectMessages(user.id);

          // Refresh unread message badges
          // dahil marked as read na ang binuksang messages.
          await loadNotifications(false);

          byId("messageInput")
            ?.focus();

        } catch (error) {

          toast(
            `Unable to open conversation: ${error.message}`
          );

        }

      });

    // =========================
    // DELETE / UNSEND MESSAGE
    // =========================

    byId("chatMessages")
      ?.addEventListener("click", async e => {

        const button =
          e.target.closest("[data-message-delete]");

        if (!button || !session) return;

        const messageId =
          button.dataset.messageId;

        const activeChat =
          byId("activeChat");

        const otherUserId =
          activeChat?.dataset.userId;

        if (!messageId || !otherUserId) return;

        const isUnsend =
          button.textContent.trim() === "Unsend";

        const confirmed = confirm(
          isUnsend
            ? "Unsend this message for everyone?"
            : "Delete this message for you?"
        );

        if (!confirmed) return;

        button.disabled = true;

        try {

          const result = await api("messages", {
            method: "DELETE",
            query: `id=${encodeURIComponent(messageId)}`
          });

          // Refresh current conversation
          await loadDirectMessages(
            otherUserId
          );

          // Refresh conversation list
          await openMessages();

          // Refresh unread badges
          await loadNotifications(false);

          if (result.mode === "unsent") {
            toast("Message unsent.");
          } else {
            toast("Message deleted for you.");
          }

        } catch (error) {

          toast(
            `Unable to delete message: ${error.message}`
          );

        } finally {

          button.disabled = false;

        }

      });

    // Send private message
    byId("messageForm")
      ?.addEventListener("submit", async e => {

        e.preventDefault();

        const activeChat =
          byId("activeChat");

        const receiverId =
          activeChat?.dataset.userId;

        const input =
          byId("messageInput");

        const text =
          input?.value.trim() || "";

        if (!receiverId || !text) return;

        try {

          await api("messages", {
            method: "POST",
            body: {
              receiverId,
              text
            }
          });

          input.value = "";

          await loadDirectMessages(
            receiverId
          );

          // Refresh conversation list para updated
          // agad ang latest message preview.
          await openMessages();

          input.focus();

        } catch (error) {

          toast(
            `Message failed: ${error.message}`
          );

        }

      });
      // =========================
      // AUTO REFRESH OPEN CHAT
      // =========================

      setInterval(async () => {

        if (!session || document.hidden) return;

        const messageOverlay =
          byId("messageOverlay");

        const activeChat =
          byId("activeChat");

        const userId =
          activeChat?.dataset.userId;

        if (
          !messageOverlay ||
          messageOverlay.classList.contains("hidden") ||
          !activeChat ||
          activeChat.classList.contains("hidden") ||
          !userId
        ) {
          return;
        }

        try {

          await loadDirectMessages(userId);

          // Kapag walang tina-type sa message search,
          // i-refresh din ang conversation list.
          const messageSearch =
            byId("messageSearchInput");

          if (
            !messageSearch ||
            messageSearch.value.trim() === ""
          ) {
            await openMessages();
          }

          // Refresh unread message badges.
          await loadNotifications(false);

        } catch (error) {

          console.error(
            "Message refresh failed:",
            error
          );

        }

      }, 3000);

  byId("publicProfilePosts")?.addEventListener("click", e => {

    const trigger =
      e.target.closest("[data-profile-post]");

    if (!trigger) return;

    const postId =
      trigger.dataset.profilePost;

    if (trigger.dataset.openComments === "true") {
      expandedCommentPosts.add(postId);
    }

    openProfilePostDetail(postId);
  });


  // Close Profile Post Detail gamit ang X
  byId("closeProfilePostBtn")?.addEventListener("click", () => {
    byId("profilePostOverlay")?.classList.add("hidden");
  });


  // Close kapag pinindot ang background
  byId("profilePostOverlay")?.addEventListener("click", e => {
    if (e.target.id === "profilePostOverlay") {
      byId("profilePostOverlay")?.classList.add("hidden");
    }
  });
    // Close Public Profile gamit ang X button
  byId("closePublicProfileBtn")?.addEventListener("click", () => {
    byId("publicProfileOverlay")?.classList.add("hidden");
  });

  // Close Public Profile kapag pinindot ang background
  byId("publicProfileOverlay")?.addEventListener("click", e => {
    if (e.target.id === "publicProfileOverlay") {
      byId("publicProfileOverlay")?.classList.add("hidden");
    }
  });

  // =========================
  // ADD FRIEND FROM PROFILE
  // =========================

  byId("publicProfileFriendBtn")
    ?.addEventListener("click", async () => {

      const button =
        byId("publicProfileFriendBtn");

      const userId =
        button?.dataset.userId;

      if (
        !button ||
        !userId ||
        !session ||
        button.disabled
      ) {
        return;
      }

      const originalText =
        button.textContent;

      button.disabled = true;
      button.textContent = "Sending...";

      try {

        await api("friends", {
          method: "POST",
          body: {
            userId
          }
        });

        toast("Friend request sent.");

        // Refresh profile para maging
        // Request Sent agad ang button.
        await openPublicProfile(userId);

      } catch (error) {

        button.disabled = false;
        button.textContent = originalText;

        toast(
          `Friend request failed: ${error.message}`
        );

      }

    });
    // =========================
    // ACCEPT / DECLINE FRIEND REQUEST
    // =========================

    const handleFriendRequest = async action => {

      const button =
        action === "accept"
          ? byId("publicProfileAcceptBtn")
          : byId("publicProfileDeclineBtn");

      const friendshipId =
        button?.dataset.friendshipId;

      if (
        !button ||
        !friendshipId ||
        !session
      ) {
        return;
      }

      const acceptButton =
        byId("publicProfileAcceptBtn");

      const declineButton =
        byId("publicProfileDeclineBtn");

      acceptButton.disabled = true;
      declineButton.disabled = true;

      try {

        await api("friends", {
          method: "PUT",
          body: {
            friendshipId,
            friendAction: action
          }
        });

        if (action === "accept") {

          toast("Friend request accepted.");

        } else {

          toast("Friend request declined.");

        }

        // Kunin ulit ang profile owner id.
        const targetUserId =
          button.dataset.userId;

        if (targetUserId) {
          await openPublicProfile(targetUserId);
        }

      } catch (error) {

        acceptButton.disabled = false;
        declineButton.disabled = false;

        toast(
          `Friend request failed: ${error.message}`
        );

      }

    };


    // ACCEPT BUTTON

    byId("publicProfileAcceptBtn")
      ?.addEventListener("click", async () => {

        await handleFriendRequest("accept");

      });


    // DECLINE BUTTON

    byId("publicProfileDeclineBtn")
      ?.addEventListener("click", async () => {

        await handleFriendRequest("decline");

      });

  // =========================
  // MESSAGE FROM PUBLIC PROFILE
  // =========================

  byId("publicProfileMessageBtn")
    ?.addEventListener("click", async () => {

      const button =
        byId("publicProfileMessageBtn");

      const userId =
        button?.dataset.userId;

      if (!userId || !session) return;

      try {

        const result = await api("public_profile", {
          query: `id=${encodeURIComponent(userId)}`
        });

        const user = result.user;

        if (!user) {
          return toast("User not found.");
        }

        const activeChat =
          byId("activeChat");

        if (activeChat) {
          activeChat.dataset.userId = user.id;
        }

        const avatar =
          byId("chatUserAvatar");

        if (avatar) {
          avatar.innerHTML =
            avatarHtml(user.avatar || "");
        }

        const name =
          byId("chatUserName");

        if (name) {
          name.textContent =
            user.name || "User";
        }

        const role =
          byId("chatUserRole");

        if (role) {
          role.textContent =
            user.role === "admin"
              ? "Administrator"
              : "Member";
        }

        // Close public profile
        byId("publicProfileOverlay")
          ?.classList.add("hidden");

        // Open messages
        byId("messageOverlay")
          ?.classList.remove("hidden");

        byId("chatEmptyState")
          ?.classList.add("hidden");

        activeChat
          ?.classList.remove("hidden");

        // Load saved private messages
        await loadDirectMessages(user.id);

        byId("messageInput")
          ?.focus();

      } catch (error) {

        toast(
          `Unable to open conversation: ${error.message}`
        );

      }

    });
  
  const openNotifications = async () => {
    if (!session) return;

    await loadNotifications(true);

    byId("notificationOverlay")?.classList.remove("hidden");
  };

  byId("notificationBtn")?.addEventListener("click", openNotifications);
  byId("closeNotificationBtn")?.addEventListener("click", () => {
    byId("notificationOverlay")?.classList.add("hidden");
  });

  byId("notificationOverlay")?.addEventListener("click", e => {
    if (e.target.id === "notificationOverlay") {
      byId("notificationOverlay")?.classList.add("hidden");
    }
  });

  byId("markAllNotificationsBtn")?.addEventListener("click", async () => {
    await markAllNotificationsRead();
  });

  // =========================
  // ACCEPT / DECLINE FROM NOTIFICATIONS
  // =========================

  byId("friendRequestList")
    ?.addEventListener("click", async e => {

      const button =
        e.target.closest(
          "[data-friend-request-action]"
        );

      if (!button || !session) {
        return;
      }

      const friendshipId =
        button.dataset.friendshipId;

      const friendAction =
        button.dataset.friendRequestAction;

      if (
        !friendshipId ||
        !["accept", "decline"].includes(friendAction)
      ) {
        return;
      }

      const requestItem =
        button.closest(
          "[data-friendship-id]"
        );

      const actionButtons =
        requestItem?.querySelectorAll(
          "[data-friend-request-action]"
        ) || [];

      actionButtons.forEach(btn => {
        btn.disabled = true;
      });

      try {

        await api("friends", {
          method: "PUT",
          body: {
            friendshipId,
            friendAction
          }
        });

        if (friendAction === "accept") {

          toast(
            "Friend request accepted."
          );

        } else {

          toast(
            "Friend request declined."
          );

        }

        // Refresh notifications + pending requests
        await loadNotifications(false);

      } catch (error) {

        actionButtons.forEach(btn => {
          btn.disabled = false;
        });

        toast(
          `Friend request failed: ${error.message}`
        );

      }

    });

  byId("notificationList")?.addEventListener("click", async e => {
    const item = e.target.closest("[data-notification-id]");

    if (!item) return;

    const notificationId =
      item.dataset.notificationId;

    const postId =
      item.dataset.postId || "";

    const commentId =
      item.dataset.commentId || "";

    const notificationType =
      item.dataset.notificationType || "";

    const actorId =
      item.dataset.actorId || "";

    const toggleButton = e.target.closest("[data-notification-toggle]");

    // Pinindot ang Mark as read / Mark as unread
    if (toggleButton) {
      e.stopPropagation();

      const currentlyRead =
        toggleButton.dataset.readState === "true";

      await setNotificationReadState(
        notificationId,
        !currentlyRead
      );

      return;
    }


    // =========================
    // FRIEND NOTIFICATIONS
    // =========================
    if (
      notificationType === "friend_request" ||
      notificationType === "friend_accepted"
    ) {

      await markNotificationRead(notificationId);

      byId("notificationOverlay")
        ?.classList.add("hidden");

      if (actorId) {
        await openPublicProfile(actorId);
      }

      return;
    }

    // Pinindot mismong notification:
    // mark as read + punta sa exact post/comment.
    await markNotificationRead(notificationId);

    await goToNotificationTarget(postId, commentId);
  });
  byId("closeEditPostBtn")?.addEventListener("click", () => {
  byId("editPostOverlay")?.classList.add("hidden");
  editingPostId = null;
  editingPostImages = [];

  const input = byId("editPostImageInput");
  if (input) input.value = "";

  renderEditPostImagePreview();
});

byId("editPostOverlay")?.addEventListener("click", e => {
  if (e.target.id === "editPostOverlay") {
    byId("editPostOverlay")?.classList.add("hidden");
    editingPostId = null;
    editingPostImages = [];

    const input = byId("editPostImageInput");
    if (input) input.value = "";

    renderEditPostImagePreview();
  }
});

byId("editPostImageInput")?.addEventListener("change", async e => {
  const files = [...e.target.files];

  if (!files.length) return;

  if (editingPostImages.length + files.length > 4) {
    e.target.value = "";
    return toast("You can have up to 4 photos per post.");
  }

  for (const file of files) {
    if (!file.type.startsWith("image/")) {
      e.target.value = "";
      return toast("Please select image files only.");
    }

    if (file.size > 5 * 1024 * 1024) {
      e.target.value = "";
      return toast("Each photo must be 5 MB or smaller.");
    }
  }

  try {
    const images = await filesToDataUrls(files);

    editingPostImages.push(...images);

    renderEditPostImagePreview();

  } catch (error) {
    toast(error.message);

  } finally {
    e.target.value = "";
  }
});

byId("removeEditPostImageBtn")?.addEventListener("click", () => {
  editingPostImages = [];

  const input = byId("editPostImageInput");
  if (input) input.value = "";

  renderEditPostImagePreview();
});

byId("editPostForm")?.addEventListener("submit", async e => {
  e.preventDefault();

  if (!editingPostId) return;

  const text = byId("editPostText").value.trim();

  if (!text && editingPostImages.length === 0) {
    return toast("Post cannot be empty.");
  }

  const category =
    byId("editPostCategory")?.value || "";

  if (!category) {
    return toast("Please select a category.");
  }

  try {
    await api("posts", {
      method: "PUT",
      query: `id=${encodeURIComponent(editingPostId)}`,
      body: {
        text,
        category,
        images: [...editingPostImages],

        // temporary backward compatibility
        image: editingPostImages[0] || ""
      }
    });

    byId("editPostOverlay").classList.add("hidden");

    editingPostId = null;
    editingPostImages = [];

    const input = byId("editPostImageInput");
    if (input) input.value = "";

    renderEditPostImagePreview();

    await loadPosts(false);
    toast("Post updated.");

  } catch (error) {
    toast(`Post update failed: ${error.message}`);
  }
});

  byId("editProfileBtn")?.addEventListener("click", () => {

    byId("profileName").value = session.name || "";
    byId("profileEmail").value = session.email || "";
    byId("profileEmail").readOnly = Boolean(session.email);
    byId("profileLocation").value = session.location || "";
    byId("profileContact").value = session.contactNumber || "";

    selectedProfileImage = "";

    const preview = byId("profilePreview");

    preview.innerHTML = avatarHtml(session.avatar);

    byId("profileOverlay").classList.remove("hidden");
    });

    byId("closeProfileBtn")?.addEventListener("click", () => {
        byId("profileOverlay").classList.add("hidden");
    });

    byId("profileImageInput")?.addEventListener("change", async e => {
        const file = e.target.files[0];

        if (!file) return;

        if (!file.type.startsWith("image/")) {
            toast("Please select an image file.");
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            toast("Profile picture must be 2 MB or smaller.");
            e.target.value = "";
            return;
        }

        selectedProfileImage = await new Promise((resolve, reject) => {
            const reader = new FileReader();

            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;

            reader.readAsDataURL(file);
        });

        byId("profilePreview").innerHTML = `
            <img
                src="${esc(selectedProfileImage)}"
                alt="Profile preview"
            >
        `;
    });

    byId("profileForm")?.addEventListener("submit", async e => {
        e.preventDefault();

        const name = byId("profileName").value.trim();
        const email = byId("profileEmail").value.trim().toLowerCase();
        const location = byId("profileLocation").value.trim();
        const contactNumber = byId("profileContact").value.trim();

        if (!name) {
            toast("Name is required.");
            return;
        }

        try {
            await updateProfile({
                name,
                email,
                location,
                contactNumber,
                avatar: selectedProfileImage
            });

            byId("profileOverlay").classList.add("hidden");

            toast("Profile updated successfully.");

        } catch (error) {
            toast(`Profile update failed: ${error.message}`);
        }
    });
  
    byId("logoutBtn")?.addEventListener("click", () => {

      session = null;

      saveSession(null);

      data = {
        posts: []
      };

      window.location.replace(FinderPawsPaths.login);

    });

  byId("postBtn")?.addEventListener("click", createPost);
  setupGlobalSearch();

  byId("postImageInput")?.addEventListener("change", async e => {
    const files = [...e.target.files];

    if (!files.length) {
      clearImage();
      return;
    }

    if (files.length > 4) {
      clearImage();
      return toast("You can upload up to 4 photos per post.");
    }

    for (const file of files) {
      if (!file.type.startsWith("image/")) {
        clearImage();
        return toast("Please select image files only.");
      }

      if (file.size > 5 * 1024 * 1024) {
        clearImage();
        return toast("Each photo must be 5 MB or smaller.");
      }
    }

    try {
      const images = await filesToDataUrls(files);
      renderPostImagePreview(images);

    } catch (error) {
      clearImage();
      toast(error.message);
    }
  });

  byId("removeImageBtn")?.addEventListener("click", clearImage);
  FinderPawsComments.setup();
  document.addEventListener("click", handleActionClick);
  document.addEventListener("submit", handleCommentSubmit);
}

async function handleActionClick(e) {
  const button = e.target.closest("[data-a]");
  if (!button || !session) return;

  const action = button.dataset.a;
  const postId = button.dataset.p;
  const commentId = button.dataset.c;
  const userId = button.dataset.user;
  const post = data.posts.find(p => p.id === postId);
  if (!post && action !== "cancel") return;

  try {
  if (action === "profile") {

    await openPublicProfile(userId);

  } else if (action === "plike") {
      await api("like_post", { method: "POST", query: `id=${encodeURIComponent(postId)}` });
      await loadPosts(false);
    } else if (action === "clike") {
      await api("like_comment", { method: "POST", query: `post_id=${encodeURIComponent(postId)}&comment_id=${encodeURIComponent(commentId)}` });
      await loadPosts(false);
    } else if (action === "toggle-comments") {

      const currentPost = button.closest(".post");

      const commentsSection =
        currentPost?.querySelector(".comments-section");

      if (!commentsSection) return;

      const isOpening =
        commentsSection.classList.contains("hidden");

      if (isOpening) {

        expandedCommentPosts.add(postId);

        commentsSection.classList.remove("hidden");

        fpSetIconLabel(button, "comment-dots", "Hide Comments");
                FinderPawsComments.autoMention(
                  currentPost.querySelector(".comment-form"),
                  {
                    id: post.authorId,
                    name: post.authorName
                  }
                );

      } else {

        expandedCommentPosts.delete(postId);

        commentsSection.classList.add("hidden");

        fpSetIconLabel(button, "comment-dots", "Comment");
      }
      } else if (action === "toggle-replies") {

        const commentId = button.dataset.c;

        const thread =
          button.closest(".comment-thread");

        const replies =
          thread?.querySelector(".comment-replies");

        if (!replies || !commentId) return;

        const isOpening =
          replies.classList.contains("hidden");

        if (isOpening) {

          expandedReplyThreads.add(commentId);

          replies.classList.remove("hidden");

          const replyCount =
            replies.querySelectorAll(".comment").length;

          button.textContent = "Hide replies";

        } else {

          expandedReplyThreads.delete(commentId);

          replies.classList.add("hidden");

          const replyCount =
            replies.querySelectorAll(".comment").length;

          button.textContent =
            `View ${replyCount} ${replyCount === 1 ? "reply" : "replies"}`;
        }

        } else if (action === "reply") {
          const c = findComment(post.comments || [], commentId);
          const currentPost = button.closest(".post");
          const form = currentPost?.querySelector(".comment-form");

          if (!c || !form) return;

          await FinderPawsComments.autoMention(
            form,
            {
              id: c.authorId,
              name: c.authorName,
              commentId: c.id
            },
            true
          );

        } else if (action === "cancel") {
          const form = button.closest(".comment-form");

          if (form) {
            FinderPawsComments.cancel(form);
          }
    } else if (action === "cedit") {
      const c = findComment(post.comments || [], commentId);
      if (!c || (c.authorId !== session.id && session.role !== "admin")) return;
      const value = prompt("Edit comment:", c.text);
      if (value === null || !value.trim()) return;
      await api("comment", { method: "PUT", query: `post_id=${encodeURIComponent(postId)}&comment_id=${encodeURIComponent(commentId)}`, body: { text: value.trim() } });
      await loadPosts(false); toast("Comment updated.");
    } else if (action === "cdel") {
      const c = findComment(post.comments || [], commentId);
      if (!c || (c.authorId !== session.id && session.role !== "admin")) return;
      if (!confirm("Delete this comment and its replies?")) return;
      await api("comment", { method: "DELETE", query: `post_id=${encodeURIComponent(postId)}&comment_id=${encodeURIComponent(commentId)}` });
      await loadPosts(false); toast("Comment deleted.");
    } else if (action === "pedit") {
      const isOwner = post.authorId === session.id;
      const isAdmin = session.role === "admin";

      if (!isOwner && !isAdmin) {
        return toast("You can only edit your own post.");
      }

      const textInput =
        document.getElementById("editPostText");

      const categoryInput =
        document.getElementById("editPostCategory");

      const overlay =
        document.getElementById("editPostOverlay");

      const imageInput =
        document.getElementById("editPostImageInput");

      editingPostId = post.id;
      editingPostImages = [...getPostImages(post)];

      if (textInput) {
        textInput.value = post.text || "";
      }

      if (categoryInput) {
        categoryInput.value = post.category || "";
      }

      if (imageInput) {
        imageInput.value = "";
      }

      renderEditPostImagePreview();

      overlay?.classList.remove("hidden");

    } else if (action === "pdel") {
      const isOwner = post.authorId === session.id;
      const isAdmin = session.role === "admin";

      if (!isOwner && !isAdmin) {
        return toast("You can only delete your own post.");
      }

      if (!confirm("Delete this post?")) return;

      await api("posts", {
        method: "DELETE",
        query: `id=${encodeURIComponent(postId)}`
      });

      await loadPosts(false);
      toast("Post deleted.");
    }
  } catch (error) { toast(`Action failed: ${error.message}`); }
}

async function handleCommentSubmit(e) {
  if (!e.target.matches(".comment-form") || !session) return;
  e.preventDefault();
  const form = e.target;
  const postId = form.dataset.p;
  const ticket = FinderPawsComments.beginSubmit(form);
  if (!ticket) return;
  let finished = false;
  try {
    await api("comment", {
      method: "POST",
      query: `id=${encodeURIComponent(postId)}`,
      body: {
        text: ticket.text,
        replyTo: ticket.replyTo
      }
    });
    FinderPawsComments.finishSubmit(ticket, true);
    finished = true;
    expandedCommentPosts.add(postId);
    if (ticket.replyTo) {
      const post = data.posts.find(post => post.id === postId);
      for (const root of post?.comments || []) {
        if (findComment([root], ticket.replyTo)) {
          expandedReplyThreads.add(root.id);
        }
      }
    }

    await loadPosts(false);
    toast(ticket.replyTo ? "Reply added." : "Comment added.");

  } catch (error) {
    toast(`Comment failed: ${error.message}`);

  } finally {
    if (!finished) {
      FinderPawsComments.finishSubmit(ticket, false);
    }
  }
}

function setupGlobalSearch() {
  const input = document.getElementById("searchInput");
  const box = document.getElementById("searchSuggestions");
  if (!input || !box) return;
  let timer;
  let version = 0;
  const categories = ["Missing", "Found", "Adoption", "Rescue", "General"];
  const hide = () => {
    clearTimeout(timer);
    version++;
    box.classList.add("hidden");
    input.setAttribute("aria-expanded", "false");
  };
  const show = () => {
    box.classList.remove("hidden");
    input.setAttribute("aria-expanded", "true");
  };
  const load = () => {
    clearTimeout(timer);
    const requestVersion = ++version;
    const query = input.value.trim();
    render();
    if (!query) { box.innerHTML = ""; hide(); return; }
    const keyword = query.toLowerCase();
    const local = categories.filter(item => item.toLowerCase().includes(keyword));
    const posts = data.posts.filter(post => (post.text || "").toLowerCase().includes(keyword)).slice(0, 3);
    const localHtml = local.map(category => `<button type="button" class="search-suggestion-item" data-search-text="${esc(category)}">${esc(category)}</button>`).join("")
      + posts.map(post => `<button type="button" class="search-suggestion-item" data-search-post="${esc(post.id)}">${esc((post.text || "").slice(0, 100))}</button>`).join("");
    box.innerHTML = '<p class="search-status" role="status">Searching people…</p>' + localHtml;
    show();
    timer = setTimeout(async () => {
      try {
        const result = await api("users", {query: `q=${encodeURIComponent(query)}`});
        if (requestVersion !== version || !session) return;
        const users = Array.isArray(result?.users) ? result.users.slice(0, 8) : [];
        box.innerHTML = (users.length ? '<p class="search-section-label">People</p>' : '<p class="search-status" role="status">No matching people.</p>')
          + users.map(user => `<button type="button" class="search-suggestion-item search-person" data-search-user="${esc(user.id)}">
              <span class="search-person-avatar">${avatarHtml(user.avatar || "")}</span>
              <span class="search-person-info"><strong>${esc(user.name || "User")}</strong><small>@${esc(user.username || "")}</small></span>
            </button>`).join("")
          + (localHtml ? '<p class="search-section-label">Posts and categories</p>' + localHtml : "");
      } catch {
        if (requestVersion !== version) return;
        box.innerHTML = '<p class="search-status" role="status">Unable to search people. Try again.</p>' + localHtml;
      }
    }, 250);
  };
  input.addEventListener("input", load);
  input.addEventListener("focus", () => { if (input.value.trim()) load(); });
  box.addEventListener("click", event => {
    const button = event.target.closest("button");
    if (!button) return;
    hide();
    if (button.dataset.searchUser) {
      input.value = "";
      render();
      openPublicProfile(button.dataset.searchUser);
    } else if (button.dataset.searchPost) {
      input.value = "";
      render();
      openProfilePostDetail(button.dataset.searchPost);
    } else if (button.dataset.searchText) {
      input.value = button.dataset.searchText;
      render();
    }
  });
  const navigate = event => {
    if (event.key === "Escape") { hide(); input.focus(); return; }
    if (box.classList.contains("hidden") || !["ArrowDown", "ArrowUp"].includes(event.key)) return;
    const buttons = [...box.querySelectorAll("button")];
    if (!buttons.length) return;
    event.preventDefault();
    const current = buttons.indexOf(document.activeElement);
    const next = event.key === "ArrowDown" ? (current + 1) % buttons.length : (current <= 0 ? buttons.length - 1 : current - 1);
    buttons[next].focus();
  };
  input.addEventListener("keydown", navigate);
  box.addEventListener("keydown", navigate);
  document.addEventListener("click", event => { if (!event.target.closest(".search-wrap")) hide(); });
  document.addEventListener("focusin", event => { if (!event.target.closest(".search-wrap")) hide(); });
}

async function start() {

  // Dashboard requires a logged-in session.
  if (!session || !session.token) {

    window.location.replace(`${FinderPawsPaths.login}?reason=SESSION_MISSING`);

    return;
  }

  setupEvents();

  applySessionUI();

  await loadPosts();

  await loadNotifications(false);


  setInterval(() => {

    if (
      session &&
      !document.hidden
    ) {

      loadPosts(false);

      loadNotifications(false);

    }

  }, 15000);

}

document.addEventListener("DOMContentLoaded", start);
