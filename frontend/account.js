const ACCOUNT_API = FinderPawsPaths.api;
const ACCOUNT_SESSION_KEY = "finderPawsExistingSession";
const accountEl = id => document.getElementById(id);
let accountSession = null;
try { accountSession = JSON.parse(localStorage.getItem(ACCOUNT_SESSION_KEY) || "null"); }
catch { accountSession = null; }

function accountMessage(text, error = false) {
  const box = accountEl("accountMessage");
  box.textContent = text;
  box.classList.toggle("error", error);
  box.hidden = false;
}

async function refreshAccount() {
  const button = accountEl("refreshAccountBtn");
  button.disabled = true;
  accountEl("accountMessage").hidden = true;
  try {
    const requestToken = accountSession?.token || "";
    const response = await fetch(`${ACCOUNT_API}?action=account_status`, {
      method: "GET",
      headers: { Authorization: `Bearer ${requestToken}` },
      cache: "no-store"
    });
    const result = await response.json().catch(() => ({}));
    const latest = JSON.parse(localStorage.getItem(ACCOUNT_SESSION_KEY) || "null");
    if (latest?.token !== requestToken) {
      window.location.reload();
      return;
    }
    if (response.status === 401 || response.status === 403) {
      localStorage.removeItem(ACCOUNT_SESSION_KEY);
      window.location.replace(`${FinderPawsPaths.login}?reason=AUTH_SESSION_INVALID`);
      return;
    }
    if (!response.ok) throw new Error(result.error || `Account request failed (${response.status}).`);
    if (!result.user) throw new Error("Account information is unavailable.");
    const user = result.user;
    // Preserve token and refresh the locally displayed verified profile details.
    accountSession = { ...accountSession, ...user };
    localStorage.setItem(ACCOUNT_SESSION_KEY, JSON.stringify(accountSession));
    accountEl("accountName").textContent = user.name || "—";
    accountEl("accountUsername").textContent = user.username || "—";
    accountEl("accountEmail").textContent = user.email || "—";
    accountEl("accountRole").textContent = user.role === "admin" ? "Administrator" : "Member";
    accountEl("emailVerificationBadge").textContent = user.emailVerified ? "EMAIL VERIFIED" : "EMAIL NOT VERIFIED";
    accountEl("emailVerificationBadge").classList.toggle("unverified", !user.emailVerified);
    accountEl("adminEmailSection").hidden = user.role !== "admin";
  } catch (error) {
    accountMessage(error.message || "Cannot connect to the server. Check PHP and MySQL.", true);
  } finally {
    button.disabled = false;
  }
}

document.addEventListener("DOMContentLoaded", () => {
  if (!accountSession?.token) {
    window.location.replace(FinderPawsPaths.login);
    return;
  }
  accountEl("refreshAccountBtn").addEventListener("click", refreshAccount);
  refreshAccount();
});
