/* First install: clear stale sessions from other local FinderPaws copies once.
   This changes only browser storage, never existing MySQL data. */
(function clearLegacyFinderPawsBrowserStateOnce() {
  const marker = "finderPawsBlankInstallPackage20261013";
  try {
    if (localStorage.getItem(marker) === "complete") return;
    localStorage.removeItem("finderPawsExistingSession");
    localStorage.removeItem("finderPawsMonitoringSystemEvents");
    sessionStorage.removeItem("finderPawsEmailVerification");
    localStorage.setItem(marker, "complete");
  } catch { /* Access to browser storage may be restricted; login still works. */ }
})();

const API_URL = FinderPawsPaths.api;
const SESSION_KEY = "finderPawsExistingSession";
const PIN_SESSION_KEY = "finderPawsEmailVerification";
const byId = id => document.getElementById(id);
let existingCredentials = null;
let pendingVerification = null;
let pinTimer = null;

async function api(action, body, token = "") {
  if (window.location.protocol === "file:") {
    throw new Error("Open FinderPaws through the PHP server (http://localhost:8001), not by double-clicking the HTML file.");
  }
  let response;
  try { response = await fetch(`${API_URL}?action=${encodeURIComponent(action)}`, {
    method:token ? "GET" : "POST", cache:"no-store",
    headers:{"Content-Type":"application/json", ...(token ? {Authorization:`Bearer ${token}`} : {})},
    body:token ? undefined : JSON.stringify(body)
  }); } catch { throw new Error("Cannot connect to the server. Check that MySQL and the PHP terminal server are running."); }
  let result = {};
  try { result = await response.json(); } catch {
    throw new Error(`The login API did not return JSON (HTTP ${response.status}). Check that the project is served by PHP and backend/php.index.php is available.`);
  }
  if (!response.ok) {
    const error = new Error((result.error || `Request failed (${response.status}).`) + (result.errorCode ? ` (${result.errorCode})` : ""));
    error.status = response.status; error.payload = result; throw error;
  }
  return result;
}
function setAuthView(view) {
  ["loginView","registerView","forgotView","verifyView"].forEach(id => {byId(id).hidden=id!==view;});
  ["loginError","loginSuccess","registerError","verifyError","verifyMessage"].forEach(id=>{byId(id).hidden=true;});
}
function message(id, text) {byId(id).textContent=text;byId(id).hidden=false;}
function busy(button, value) {
  button.disabled=value;button.dataset.label ||= button.textContent;button.dataset.labelHtml ||= button.innerHTML;
  if(value) button.textContent="Please wait…"; else button.innerHTML=button.dataset.labelHtml;
}
function clearVerification() {
  existingCredentials=null;pendingVerification=null;
  try {sessionStorage.removeItem(PIN_SESSION_KEY);} catch { /* In-memory verification still works. */ }
  clearInterval(pinTimer);pinTimer=null;byId("verifyForm").reset();
}
function updateResendButton() {
  const button=byId("resendPinBtn");
  const remaining=Math.max(0,Math.ceil(((pendingVerification?.resendAt||0)-Date.now())/1000));
  button.disabled=!!remaining || !pendingVerification || button.dataset.busy==="true";
  button.textContent=remaining ? `Resend PIN in ${remaining}s` : "Resend PIN";
}
function showPin(result) {
  existingCredentials=null;
  pendingVerification={challengeId:result.challengeId,email:result.email,expiresAt:result.expiresAt,
    resendAt:Date.now()+(result.resendAfter||60)*1000};
  try {sessionStorage.setItem(PIN_SESSION_KEY,JSON.stringify(pendingVerification));} catch { /* Optional refresh recovery. */ }
  renderPin();message("verifyMessage",result.message);
}
function renderPin() {
  setAuthView("verifyView");byId("verifyEmailForm").hidden=true;byId("verifyForm").hidden=false;
  byId("verifyEmailDisplay").textContent=pendingVerification.email;
  byId("pinExpiryNote").textContent=`PIN expires at ${new Date(pendingVerification.expiresAt).toLocaleTimeString()}. Use the newest PIN after a resend.`;
  clearInterval(pinTimer);pinTimer=setInterval(updateResendButton,1000);updateResendButton();byId("verificationPin").focus();
}

document.addEventListener("DOMContentLoaded",()=>{
  byId("loginForm").addEventListener("submit",async event=>{
    event.preventDefault();byId("loginError").hidden=true;
    const button=byId("loginSubmitBtn");if(button.disabled)return;busy(button,true);
    const username=byId("loginUsername").value.trim(),password=byId("loginPassword").value;
    try {
      const result=await api("login",{username,password});
      if (!result.user?.id || typeof result.token !== "string" || !/^[a-f0-9]{64}$/i.test(result.token)) {
        throw new Error("The login response did not include a valid session. Restart START_FINDERPAWS.ps1 from this project folder and reload this page with Ctrl+Shift+R.");
      }
      // Check both account and dashboard authentication before leaving login.
      const verified = await api("account_status", undefined, result.token);
      if (verified.user?.id !== result.user.id) throw new Error("The server returned a different account. Restart the FinderPaws website server and try again.");
      await api("notifications", undefined, result.token);
      const nextSession = {...result.user, ...verified.user, token:result.token};
      localStorage.setItem(SESSION_KEY,JSON.stringify(nextSession));
      const saved = JSON.parse(localStorage.getItem(SESSION_KEY) || "null");
      if (saved?.token !== result.token) throw new Error("Chrome could not save your login session. Allow site storage for this address and try again.");
      byId("loginPassword").value="";window.location.replace(FinderPawsPaths.dashboard);
    } catch(error) {
      if(error.payload?.verificationRequired) {
        clearVerification();existingCredentials={username,password};setAuthView("verifyView");
        byId("loginPassword").value="";byId("verifyForm").hidden=true;byId("verifyEmailForm").hidden=false;
        byId("existingVerificationEmail").value=error.payload.email||"";
        byId("existingVerificationEmail").readOnly=!error.payload.needsEmail;
        byId("verifyEmailDisplay").textContent="Verify your existing account";
        message("verifyMessage",error.payload.needsEmail ? "Enter an email address for this account. A PIN will be sent there." : "Your password was accepted. Send a PIN to the email linked to your account.");
      } else message("loginError",error.message);
    } finally {busy(button,false);}
  });
  byId("registerForm").addEventListener("submit",async event=>{
    event.preventDefault();byId("registerError").hidden=true;
    const button=byId("registerSubmitBtn");if(button.disabled)return;
    const password=byId("registerPassword").value;
    if(password!==byId("registerConfirm").value){message("registerError","Passwords do not match.");return;}
    const bytes=new TextEncoder().encode(password).length;
    if(Array.from(password).length<10 || bytes>72){message("registerError","Use a password of at least 10 characters, within 72 bytes.");return;}
    busy(button,true);
    try {
      const result=await api("register",{name:byId("registerName").value.trim(),username:byId("registerUsername").value.trim(),
        email:byId("registerEmail").value.trim().toLowerCase(),password});
      byId("registerForm").reset();clearVerification();showPin(result);
    } catch(error) {message("registerError",error.message);} finally {busy(button,false);}
  });
  byId("verifyEmailForm").addEventListener("submit",async event=>{
    event.preventDefault();byId("verifyError").hidden=true;
    const button=byId("sendExistingPinBtn");if(button.disabled)return;busy(button,true);
    try {
      if(!existingCredentials)throw new Error("Log in again to start verification.");
      const result=await api("account_verify_start",{...existingCredentials,email:byId("existingVerificationEmail").value.trim().toLowerCase()});
      byId("verifyEmailForm").reset();showPin(result);
    } catch(error) {message("verifyError",error.message);} finally {busy(button,false);}
  });
  byId("verifyForm").addEventListener("submit",async event=>{
    event.preventDefault();byId("verifyError").hidden=true;
    const button=byId("verifyPinBtn");if(button.disabled)return;busy(button,true);
    try {
      if(!pendingVerification)throw new Error("Start email verification again.");
      const result=await api("email_pin_verify",{challengeId:pendingVerification.challengeId,pin:byId("verificationPin").value.trim()});
      clearVerification();setAuthView("loginView");byId("loginUsername").value=result.email;
      message("loginSuccess",result.message);byId("loginPassword").focus();
    } catch(error) {message("verifyError",error.message);} finally {busy(button,false);}
  });
  byId("resendPinBtn").addEventListener("click",async()=>{
    const button=byId("resendPinBtn");if(button.disabled || !pendingVerification)return;
    button.dataset.busy="true";button.disabled=true;byId("verifyError").hidden=true;
    try {
      const result=await api("email_pin_resend",{challengeId:pendingVerification.challengeId});
      byId("verificationPin").value="";showPin(result);
    } catch(error) {message("verifyError",error.message);} finally {button.dataset.busy="false";updateResendButton();}
  });
  byId("createAccountBtn").addEventListener("click",()=>{clearVerification();setAuthView("registerView");});
  byId("forgotPasswordBtn").addEventListener("click",()=>{clearVerification();setAuthView("forgotView");});
  document.querySelectorAll("[data-login-view]").forEach(button=>button.addEventListener("click",()=>{
    clearVerification();byId("registerForm").reset();byId("loginPassword").value="";setAuthView("loginView");
  }));
  document.querySelectorAll("[data-toggle-target]").forEach(button=>button.addEventListener("click",()=>{
    const input=byId(button.dataset.toggleTarget);input.type=input.type==="password" ? "text" : "password";
    button.setAttribute("aria-label",input.type==="password" ? "Show password" : "Hide password");
    fpSetIconLabel(button, input.type==="password" ? "eye" : "eye-slash", input.type==="password" ? "Show" : "Hide");
  }));
  setAuthView("loginView");
  const reason = new URL(window.location.href).searchParams.get("reason");
  const reasons = {
    AUTH_HEADER_MISSING:"The server did not receive your login token (AUTH_HEADER_MISSING). Restart the website with START_FINDERPAWS.ps1 and log in again.",
    AUTH_HEADER_INVALID:"The server received an invalid login token (AUTH_HEADER_INVALID). Log in again.",
    AUTH_SESSION_INVALID:"Your saved login was rejected (AUTH_SESSION_INVALID). Another login may have replaced it. Log in again.",
    SESSION_MISSING:"Chrome could not find your saved login. Use the same localhost address and port you used to sign in."
  };
  if (reasons[reason]) message("loginError", reasons[reason]);
  try {
    const saved=JSON.parse(sessionStorage.getItem(PIN_SESSION_KEY)||"null");
    if(saved && /^[a-f0-9]{64}$/.test(saved.challengeId) && typeof saved.email==="string" && Number.isFinite(new Date(saved.expiresAt).getTime())) {
      pendingVerification=saved;renderPin();message("verifyMessage","Continue verification with the PIN sent to your email, or request a new PIN.");
    }
  } catch { /* An invalid browser draft cannot activate an account. */ }
  window.addEventListener("pagehide",()=>{existingCredentials=null;});
});
