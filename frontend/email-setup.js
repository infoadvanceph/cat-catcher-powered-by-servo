const SETUP_API="../backend/php.index.php";
const setupEl=id=>document.getElementById(id);
let setupCredentials=null,setupRevision=null,setupBusy=false;
function setupMessage(text,error=false){const box=setupEl("setupMessage");box.textContent=text;box.classList.toggle("error",error);box.hidden=false;}
function setupSetBusy(value){setupBusy=value;setupEl("openSenderSetupBtn").disabled=value;setupEl("senderSettingsFields").disabled=value;setupEl("closeSenderSetupBtn").disabled=value;fpSetIconLabel(setupEl("testAndSaveSenderBtn"),value ? "arrows-rotate" : "floppy-disk",value ? "Checking connection…" : "Test Connection & Save");}
async function setupApi(action,body){
 let response;
 try{response=await fetch(`${SETUP_API}?action=${encodeURIComponent(action)}`,{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(body)});}catch{throw new Error("Cannot connect to the system. Start MySQL and the PHP server, then open this page from that server.");}
 let payload={};try{payload=await response.json();}catch{}
 if(!response.ok)throw new Error(payload.error||`Request failed (${response.status}).`);
 return payload;
}
function setupProvider(){const gmail=setupEl("senderProvider").value==="gmail";setupEl("customSenderSettings").hidden=gmail;setupEl("gmailSenderHelp").hidden=!gmail;}
function setupRender(sender){
 setupRevision=sender.revision;
 const settings=sender.settings;
 setupEl("senderEnvironmentNote").hidden=!sender.managedByEnvironment;setupEl("senderSettingsForm").hidden=sender.managedByEnvironment;
 setupEl("senderStatusTitle").textContent=settings ? "Sender settings found" : "Sender setup needed";
 setupEl("senderStatusDescription").textContent=settings ? (settings.testedAt ? `Connection verified on ${new Date(settings.testedAt).toLocaleString()}. Users can request PIN emails.` : "Existing sender settings are present. Test and save them here to confirm the connection.") : "Enter one sender account below. Its credentials are used to send verification PINs to users.";
 if(settings){
  setupEl("setupSenderEmail").value=settings.fromEmail;setupEl("senderDisplayName").value=settings.fromName;
  setupEl("setupSmtpHost").value=settings.host;setupEl("setupSmtpPort").value=String(settings.port);setupEl("setupSmtpEncryption").value=settings.encryption;setupEl("setupSmtpUsername").value=settings.username;
  setupEl("senderProvider").value=settings.host.toLowerCase()==="smtp.gmail.com"&&Number(settings.port)===587&&settings.encryption==="tls" ? "gmail" : "custom";
 }
 setupProvider();
}
function setupClose(){
 setupCredentials=null;setupRevision=null;setupEl("adminAccessForm").reset();setupEl("senderSettingsForm").reset();setupEl("setupSenderPassword").type="password";fpSetIconLabel(setupEl("showSenderPasswordBtn"),"eye","Show");setupEl("showSenderPasswordBtn").setAttribute("aria-label","Show sender App Password");
 setupEl("senderSettingsSection").hidden=true;setupEl("adminAccessSection").hidden=false;setupEl("setupMessage").hidden=true;setupProvider();
}
document.addEventListener("DOMContentLoaded",()=>{
 const secure=window.location.protocol==="https:" || ["localhost","127.0.0.1","[::1]"].includes(window.location.hostname);
 if(!secure){setupEl("adminAccessForm").hidden=true;setupMessage("Open this page using HTTPS or http://localhost:8000/frontend/email-setup.html before entering administrator credentials.",true);return;}
 try{const session=JSON.parse(localStorage.getItem("finderPawsExistingSession")||"null");if(session?.role==="admin")setupEl("setupAdminUsername").value=session.username||"";}catch{}
 setupEl("adminAccessForm").addEventListener("submit",async event=>{
  event.preventDefault();if(setupBusy)return;setupSetBusy(true);setupEl("setupMessage").hidden=true;
  const credentials={adminUsername:setupEl("setupAdminUsername").value.trim(),adminPassword:setupEl("setupAdminPassword").value};
  try{const result=await setupApi("admin_mail_status",credentials);setupCredentials=credentials;setupRender(result.sender);setupEl("setupAdministratorName").textContent=`Administrator: ${result.administrator.name} (@${result.administrator.username})`;setupEl("adminAccessSection").hidden=true;setupEl("senderSettingsSection").hidden=false;}
  catch(error){setupMessage(error.message,true);}finally{setupEl("setupAdminPassword").value="";setupSetBusy(false);}
 });
 setupEl("senderProvider").addEventListener("change",setupProvider);
 setupEl("showSenderPasswordBtn").addEventListener("click",()=>{const input=setupEl("setupSenderPassword"),button=setupEl("showSenderPasswordBtn");input.type=input.type==="password" ? "text" : "password";fpSetIconLabel(button,input.type==="password" ? "eye" : "eye-slash",input.type==="password" ? "Show" : "Hide");button.setAttribute("aria-label",input.type==="password" ? "Show sender App Password" : "Hide sender App Password");});
 setupEl("closeSenderSetupBtn").addEventListener("click",()=>{if(!setupBusy)setupClose();});
 setupEl("refreshSenderStatusBtn").addEventListener("click",async()=>{
  if(setupBusy||!setupCredentials)return;setupSetBusy(true);
  try{const result=await setupApi("admin_mail_status",setupCredentials);setupRender(result.sender);setupMessage("Saved sender status refreshed.");}catch(error){setupMessage(error.message,true);}finally{setupSetBusy(false);}
 });
 setupEl("senderSettingsForm").addEventListener("submit",async event=>{
  event.preventDefault();if(setupBusy)return;if(!setupCredentials||!setupRevision){setupMessage("Authenticate as the administrator again.",true);return;}
  const gmail=setupEl("senderProvider").value==="gmail",email=setupEl("setupSenderEmail").value.trim().toLowerCase();
  const body={...setupCredentials,revision:setupRevision,senderEmail:email,senderPassword:setupEl("setupSenderPassword").value,senderName:setupEl("senderDisplayName").value.trim(),
   host:gmail ? "smtp.gmail.com" : setupEl("setupSmtpHost").value.trim(),port:gmail ? 587 : Number(setupEl("setupSmtpPort").value),encryption:gmail ? "tls" : setupEl("setupSmtpEncryption").value,
   smtpUsername:gmail ? email : setupEl("setupSmtpUsername").value.trim()||email};
  setupSetBusy(true);setupMessage("Testing the secure sender connection. Settings will save only if authentication succeeds.");
  try{const result=await setupApi("admin_mail_save",body);setupRender(result.sender);setupMessage(result.message);}
  catch(error){setupMessage(error.message,true);}finally{setupEl("setupSenderPassword").value="";setupEl("setupSenderPassword").type="password";fpSetIconLabel(setupEl("showSenderPasswordBtn"),"eye","Show");setupEl("showSenderPasswordBtn").setAttribute("aria-label","Show sender App Password");setupSetBusy(false);}
 });
 window.addEventListener("pagehide",()=>{setupCredentials=null;setupEl("setupAdminPassword").value="";setupEl("setupSenderPassword").value="";});
});
