/* CRM prospects immobiliers — version autonome (API PHP + MariaDB). Données : location, vente, biens + paramètres (schéma v1) */
{
'use strict';
/* ---------- utilitaires ---------- */
const $=(s,r=document)=>r.querySelector(s);
const $$=(s,r=document)=>Array.from(r.querySelectorAll(s));
const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const pad=n=>String(n).padStart(2,'0');
const iso=d=>d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate());
const today=()=>iso(new Date());
const ymd=s=>{const [y,m,d]=String(s).split('-').map(Number);return new Date(y,(m||1)-1,d||1)};
const addDays=(s,n)=>{const d=ymd(s);d.setDate(d.getDate()+n);return iso(d)};
const addMonths=(s,n)=>{const d=ymd(s);d.setMonth(d.getMonth()+n);return iso(d)};
const fmtD=s=>s?ymd(s).toLocaleDateString('fr-FR',{day:'numeric',month:'short',year:'numeric'}):'—';
const fmtW=s=>s?ymd(s).toLocaleDateString('fr-FR',{weekday:'short',day:'numeric',month:'short'}):'—';
const num=v=>+v||0;
const has=v=>v!==null&&v!==undefined&&v!==''&&!(Array.isArray(v)&&!v.length);
const eur=n=>num(n)?Math.round(num(n)).toLocaleString('fr-FR')+' €':'';
const keur=n=>{n=num(n);return !n?'':n>=1e6?(n/1e6).toLocaleString('fr-FR',{maximumFractionDigits:2})+' M€':n>=1e4?Math.round(n/1e3).toLocaleString('fr-FR')+' k€':eur(n)};
const norm=s=>String(s??'').normalize('NFD').replace(/[̀-ͯ]/g,'').toLowerCase().replace(/\s+/g,' ').trim();
const normTel=s=>{let d=String(s??'').replace(/\D/g,'');if(d.startsWith('0033'))d='0'+d.slice(4);else if(d.startsWith('33')&&d.length===11)d='0'+d.slice(2);return d.length>=9?d:''};
const normMail=s=>{const m=String(s??'').trim().toLowerCase();return m.includes('@')?m:''};
const arr=v=>Array.isArray(v)?v:has(v)?[v]:[];
const maxD=(...a)=>a.filter(Boolean).sort().pop()||null;
const uid=()=>Date.now().toString(36)+Math.random().toString(36).slice(2,8);
const inList=(v,list)=>{const n=norm(v);return !!n&&arr(list).some(x=>norm(x)===n)};
const secIn=(v,list)=>{const n=norm(v);return !!n&&arr(list).some(x=>{const m=norm(x);return m===n||m.startsWith(n+' ')||n.startsWith(m+' ')})};
const median=a=>{if(!a.length)return 0;const s=[...a].sort((x,y)=>x-y),m=s.length>>1;return s.length%2?s[m]:(s[m-1]+s[m])/2};
const plural=(n,s,p)=>n+' '+(n>1?(p||s+'s'):s);

/* ---------- référentiels ---------- */
const QUAL=[
  {k:'Urgent',s:'immédiatement ou sous un mois',c:'#e5372b',d:'Immédiatement ou sous un mois',r:4},
  {k:'Court terme',s:'entre 1 et 3 mois',c:'#f5871f',d:'Entre 1 et 3 mois',r:3},
  {k:'Moyen terme',s:'entre 3 et 6 mois',c:'#f2c230',d:'Entre 3 et 6 mois',r:2},
  {k:'Long terme',s:'dans plus de 6 mois',c:'#2fa866',d:'Dans plus de 6 mois',r:1},
  {k:'Non défini',s:'pas encore de date précise',c:'#8a93a3',d:'Pas encore de date précise',r:1}];
const QR=Object.fromEntries(QUAL.map(q=>[q.k,q]));
// anciennes valeurs (première version) -> nouvelles
const URG2Q={'Immédiat':'Urgent','1 à 3 mois':'Court terme','3 à 6 mois':'Moyen terme','Plus de 6 mois':'Long terme'};
const OLDQ={'Chaud':'Urgent','Tiède':'Court terme','À suivre':'Moyen terme','Long terme':'Long terme'};
const OLDST={'Nouveau':'En recherche','Qualifié':'En recherche','En recherche':'En recherche','Biens proposés':'Bien proposé','Visite effectuée':'Visite effectuée','Dossier déposé':'Dossier ou offre en cours','Offre faite':'Dossier ou offre en cours','Bail signé avec nous':'Projet concrétisé avec nous','Acquis avec nous':'Projet concrétisé avec nous','Trouvé ailleurs':'Projet concrétisé ailleurs','Acheté ailleurs':'Projet concrétisé ailleurs','Abandonné':'Recherche abandonnée'};
const O={
  origine:['Leboncoin','SeLoger','Site de l’agence','Recommandation','Réseau','Vitrine / agence','Réseaux sociaux','Appel entrant','Autre'],
  typesL:['Studio','T1','T2','T3','T4','T5 et +','Maison','Colocation','Local professionnel','Bureau','Parking / garage'],
  typesV:['Appartement','Maison','Immeuble','Commerce / local','Bureau','Terrain','Parking / garage'],
  meuble:['Meublé','Non meublé','Indifférent'],
  duree:['Longue durée','Courte durée / saisonnière','Bail mobilité','Indifférent'],
  garantie:['Garant physique','Visale','Garantie bancaire / autre','Aucune'],
  dossier:['Complet','Incomplet','Non transmis'],
  fin:['Comptant','Crédit bancaire','Apport + crédit'],
  banque:['Aucune démarche','Simulation','Accord de principe','Offre de prêt'],
  cond:['Non','Oui'],
  objectif:['Résidence principale','Résidence secondaire','Investissement locatif','Achat-revente','Local professionnel','Autre'],
  travaux:['Aucun travaux','Petits travaux','Gros œuvre'],
  occupation:['Libre','Loué','Indifférent'],
  st:['En recherche','Bien proposé','Visite programmée','Visite effectuée','Dossier ou offre en cours','Projet concrétisé avec nous','Projet concrétisé ailleurs','Recherche abandonnée'],
  crit:['Parking','Garage','Terrasse','Balcon','Jardin','Ascenseur','Cave','Proximité gare','Proximité commerces','Proximité écoles','Plain-pied','Rez-de-chaussée','Dernier étage','Lumineux','Calme','Vue dégagée','Animaux acceptés','Accès PMR','Fibre','Piscine','Chauffage individuel','Double vitrage'],
  preuve:['Accord oral lors d’un appel','SMS reçu','E-mail reçu','Formulaire signé','Autre'],
  histT:['Appel','SMS','Email','Rendez-vous','Visite','Bien proposé','Note'],
  etat:['Neuf','Très bon état','Bon état','À rafraîchir','À rénover','Gros travaux'],
  diffusion:['Réseau uniquement (avant diffusion)','Diffusé sur les portails'],
  stB:['Disponible','Sous option / offre','Loué / vendu','Retiré'],
  meubleB:['Non meublé','Meublé'],
  dureeB:['Longue durée','Courte durée / saisonnière','Bail mobilité'],
  occB:['Libre','Loué']};
const CLOSED_ST=['Projet concrétisé avec nous','Projet concrétisé ailleurs','Recherche abandonnée'];
const CLOSED={location:CLOSED_ST,vente:CLOSED_ST};
const NOGENT=['Nogent-sur-Seine','Romilly-sur-Seine','Pont-sur-Seine','Marnay-sur-Seine','Saint-Aubin','Fontaine-Mâcon','La Motte-Tilly','Le Mériot','Courceroy','Ferreux-Quincey','Fontenay-de-Bossery','Bouy-sur-Orvin','Soligny-les-Étangs','Traînel','Villenauxe-la-Grande'];
const DEF_S={retention:36,frais:8,societe:'',contactRGPD:'',secteurs:['Troyes centre','Sainte-Savine','Saint-André-les-Vergers','La Chapelle-Saint-Luc','Saint-Julien-les-Villas','Pont-Sainte-Marie','Rosières-près-Troyes','Bréviandes','Saint-Parres-aux-Tertres','Lavau',...NOGENT]};

const ESS=(k)=>['L’essentiel',[['prenom','Prénom'],['nom','Nom'],['tel','Téléphone','tel'],['budget',k==='location'?'Budget mensuel max, charges comprises (€)':'Budget max d’acquisition, frais inclus (€)','number'],['secteurs','Secteurs recherchés','tags','secteurs'],['types','Types de bien recherchés','multi',k==='location'?O.typesL:O.typesV],['qualif',k==='location'?'Quand souhaite-t-il louer ?':'Quand souhaite-t-il acheter ?','qual'],...(k==='vente'?[['surfMin','Surface min (m²)','number'],['objectif','Pour y habiter ou pour investir ?','select',O.objectif],['travaux','Travaux acceptés','select',O.travaux],['banque','Démarches auprès des banques','select',O.banque]]:[]),['statut','Où en sommes-nous avec ce prospect ?','select',O.st]]];
const CONTACT=['Coordonnées et origine',[['email','Email','email'],['entree','Entrée dans la base','date'],['origine','Origine du contact','select',O.origine]]];
const CRIT=['Critères',[['souhaits','Critères souhaités','tags','crit','Préférences : améliorent le score'],['imperatifs','Critères impératifs et non négociables','tags','crit','Un bien qui ne les a pas est écarté']]];
const SUIVI=['Suivi',[['dernier','Date du dernier échange','date'],['relance','Prochaine relance','date'],['commentaires','Commentaires et observations','area']]];
const AUTH=['Autorisation de contact',[['okTel','Accepte de recevoir nos nouvelles offres par téléphone','check'],['okSms','Accepte de recevoir nos nouvelles offres par SMS','check'],['okMail','Accepte de recevoir nos nouvelles offres par e-mail','check'],['stop','Ne plus contacter','check'],['consentDate','Date de l’accord','date',null,'Remplie automatiquement quand une case est cochée'],['consentPreuve','Preuve de l’accord','select',O.preuve],['contactEntrant','Dernier contact à son initiative','date',null,'Point de départ de la durée de conservation']]];
const SPEC={
  location:[ESS('location'),CONTACT,
    ['Projet en détail',[['secteursAlt','Autres secteurs acceptés','tags','secteurs'],['surfMin','Surface min (m²)','number'],['chambresMin','Chambres min','number'],['meuble','Meublé','select',O.meuble],['duree','Durée de location','select',O.duree],['emmenagement','Emménagement souhaité','date']]],
    ['Dossier locatif',[['garantie','Garant ou Visale','select',O.garantie],['dossier','État du dossier locatif','select',O.dossier],['revenus','Revenus mensuels déclarés (€)','number',null,'Seulement si nécessaire. Aucune pièce justificative dans cet outil.']]],
    CRIT,SUIVI,AUTH],
  vente:[ESS('vente'),CONTACT,
    ['Financement',[['apport','Apport personnel déclaré (€)','number'],['fin','Financement','select',O.fin],['cond','Achat conditionné à une vente','select',O.cond],['nbAcq','Acquisitions envisagées','number']]],
    ['Projet en détail',[['secteursAlt','Autres secteurs acceptés','tags','secteurs'],['chambresMin','Chambres min','number'],['occupation','Bien libre ou loué','select',O.occupation],['rendement','Rendement brut min (%)','number',null,'Pour les investisseurs']]],
    CRIT,SUIVI,AUTH]};
const okAny=p=>!!(p.okTel||p.okSms||p.okMail);
const okChan=p=>[p.okTel&&'téléphone',p.okSms&&'SMS',p.okMail&&'e-mail'].filter(Boolean);
// remet les fiches de la première version au nouveau vocabulaire (en mémoire ; enregistré à la prochaine modification)
function normP(p){
  if(p.qualif==='Inactif'){p.qualif=null;if(!CLOSED_ST.includes(OLDST[p.statut]||p.statut))p.statut='Recherche abandonnée'}
  if(OLDQ[p.qualif])p.qualif=OLDQ[p.qualif];
  if(!p.qualif&&URG2Q[p.urgence])p.qualif=URG2Q[p.urgence];
  if(OLDST[p.statut])p.statut=OLDST[p.statut];
  if(OLDTRAV[p.travaux])p.travaux=OLDTRAV[p.travaux];
  if(p.consent==='Accordé'&&p.okTel===undefined&&p.okSms===undefined&&p.okMail===undefined){const pr=arr(p.prefs);p.okTel=pr.includes('Téléphone');p.okSms=pr.includes('SMS')||pr.includes('WhatsApp');p.okMail=pr.includes('Email')}
  return p;
}
const bienSpec=op=>[
  ['Le bien',[['op','Opération','seg',['Location','Vente']],['ref','Référence ou intitulé'],['type','Type de bien','select',op==='Vente'?O.typesV:O.typesL],['secteur','Secteur','tag1','secteurs'],['adresse','Adresse'],['surface','Surface (m²)','number'],['chambres','Chambres','number'],['etat','État général','select',O.etat],['dispo','Disponibilité','date']]],
  ['Prix et conditions',op==='Vente'
    ?[['prix','Prix de vente FAI (€)','number'],['frais','Frais d’acquisition estimés (%)','number',null,'Laisser vide pour le taux par défaut ('+String(S.frais).replace('.',',')+' %)'],['occupation','Occupation','select',O.occB],['loyerActuel','Loyer actuel mensuel (€)','number',null,'Pour calculer le rendement des investisseurs']]
    :[['prix','Loyer mensuel charges comprises (€)','number'],['meuble','Meublé','select',O.meubleB],['duree','Type de bail','select',O.dureeB]]],
  ['Caractéristiques et équipements',[['equip','Équipements','tags','crit','Comparés aux critères souhaités et impératifs']]],
  ['Commercialisation',[['diffusion','Diffusion','select',O.diffusion],['statutB','Statut du bien','select',O.stB],['notes','Notes','area']]]];
const fieldsOf=spec=>spec.flatMap(g=>g[1]);
const LBL={};for(const k of ['location','vente'])for(const f of fieldsOf(SPEC[k]))LBL[f[0]]=f[1];

/* ---------- thème clair / sombre ---------- */
const THEMES=['auto','light','dark'],TL={auto:'◐ Thème auto',light:'☀ Thème clair',dark:'☾ Thème sombre'};
const ROOT_THEME=document.documentElement.getAttribute('data-theme');
let theme='auto';try{theme=localStorage.getItem('crm-theme')||'auto'}catch(e){}
function applyTheme(){
  const r=document.documentElement;
  if(theme==='auto'){if(ROOT_THEME)r.setAttribute('data-theme',ROOT_THEME);else r.removeAttribute('data-theme')}else r.setAttribute('data-theme',theme);
  const b=document.getElementById('themeBtn');if(b){b.textContent=TL[theme];b.title='Thème : '+({auto:'automatique (suit l’appareil)',light:'clair',dark:'sombre'})[theme]+'. Cliquer pour changer.'}
}
document.addEventListener('click',e=>{if(!e.target.closest('#themeBtn'))return;theme=THEMES[(THEMES.indexOf(theme)+1)%3];try{localStorage.setItem('crm-theme',theme)}catch(x){}applyTheme()});
applyTheme();

/* ---------- état ---------- */
const KINDS=['location','vente'];
const KL={location:'Location',vente:'Achat'};
const D={location:[],vente:[],biens:[]};
const ready={location:false,vente:false,biens:false};
const fresh={location:false,vente:false,biens:false};
let S=Object.assign({},DEF_S);
let EXT_ERR='',me=null,ME=null,CSRF='',REV=0,USERS={},mode='wait',ro=false,admin=false,view='tableau',kind='location',cur=null,busy=false,pollT=0;
const newF=()=>({q:'',qual:[],statut:'',type:'',secteur:'',bmin:'',bmax:'',origine:'',ready:'',relance:'',stop:'hide',dup:false,extra:[],sort:'prio'});
const F={location:newF(),vente:newF()};
const FB={q:'',op:'',st:'actifs'};
let DUP=new Map(),PROP=new Map();

const isActive=(k,p)=>!p.anon&&!CLOSED_ST.includes(p.statut);
const name=p=>p.anon?'Fiche anonymisée':[p.prenom,(p.nom||'').toUpperCase()].filter(Boolean).join(' ')||'Sans nom';
const qdot=q=>`<span class="qd" style="--q:${QR[q]?QR[q].c:'transparent'}" title="${esc(q||'Délai non renseigné')}"></span>`;
const bienActive=b=>!b.statutB||b.statutB==='Disponible'||b.statutB==='Sous option / offre';
const bienLabel=b=>b?[b.ref||b.type||'Bien',b.secteur,b.op==='Location'?(eur(b.prix)&&eur(b.prix)+'/mois'):keur(b.prix)].filter(Boolean).join(' · '):'';
const retStart=p=>maxD(p.entree,p.contactEntrant)||p.maj||today();
const retEnd=p=>addMonths(retStart(p),num(S.retention)||36);

function toast(m){const t=$('#toast');t.textContent=m;t.classList.add('on');clearTimeout(toast.h);toast.h=setTimeout(()=>t.classList.remove('on'),3200)}
function note(m){const n=$('#note');n.textContent=m;n.hidden=!m}

function buildIdx(){
  DUP=new Map();PROP=new Map();
  for(const k of KINDS)for(const p of D[k]){
    for(const key of keysOf(p)){if(!DUP.has(key))DUP.set(key,[]);DUP.get(key).push({k,id:p.id})}
    for(const e of arr(p.hist))if(e.bien){if(!PROP.has(e.bien))PROP.set(e.bien,[]);PROP.get(e.bien).push({k,id:p.id,d:e.d,t:e.t})}
  }
}
const keysOf=p=>[normTel(p.tel)&&'t:'+normTel(p.tel),normMail(p.email)&&'m:'+normMail(p.email)].filter(Boolean);
function dupsOf(k,p){const out=new Map();for(const key of keysOf(p))for(const x of DUP.get(key)||[])if(!(x.k===k&&x.id===p.id))out.set(x.k+'/'+x.id,x);return [...out.values()]}
const getP=(k,id)=>D[k].find(x=>x.id===id);

/* ---------- matching ---------- */
const TRANK={Studio:1,T1:1,T2:2,T3:3,T4:4,'T5 et +':5};
const TRAV_LVL={'Aucun travaux':0,'Petits travaux':1,'Gros œuvre':3};
const OLDTRAV={'Aucun':'Aucun travaux','Rafraîchissement':'Petits travaux','Rénovation':'Gros œuvre','Gros travaux':'Gros œuvre'};
const ETAT_LVL={'Neuf':0,'Très bon état':0,'Bon état':0,'À rafraîchir':1,'À rénover':2,'Gros travaux':3};
const LVL=['Écarté','À étudier','Compatible','Très compatible'];
function evalMatch(b,p,k){
  const C=[],add=(l,s,imp,w,det,v)=>C.push({l,s,imp,w,det,v});
  const vente=k==='vente',cost=num(b.prix)*(vente?1+(has(b.frais)?num(b.frais):num(S.frais))/100:1);
  const money=n=>vente?keur(n):eur(n);
  if(!num(p.budget))add('Budget','miss',true,30,'budget du prospect non renseigné');
  else if(!num(b.prix))add('Budget','miss',true,30,'prix du bien non renseigné');
  else if(cost<=num(p.budget))add('Budget','ok',true,30,money(cost)+(vente?' frais inclus':'')+' pour '+money(p.budget));
  else if(cost<=num(p.budget)*1.05)add('Budget','part',true,30,'dépasse le budget de '+Math.max(1,Math.round((cost/num(p.budget)-1)*100))+' %');
  else add('Budget','ko',true,30,money(cost)+(vente?' frais inclus':'')+' pour '+money(p.budget)+' max');
  const sp=arr(p.secteurs),sa=arr(p.secteursAlt);
  if(!b.secteur)add('Secteur','miss',true,25,'secteur du bien non renseigné');
  else if(!sp.length&&!sa.length)add('Secteur','miss',true,25,'secteurs du prospect non renseignés');
  else if(secIn(b.secteur,sp))add('Secteur','ok',true,25,b.secteur);
  else if(secIn(b.secteur,sa))add('Secteur','part',true,25,b.secteur+' (secteur accepté)',.6);
  else add('Secteur','ko',true,25,b.secteur+' hors de ses secteurs');
  const ty=arr(p.types);
  if(!b.type)add('Type','miss',true,20,'type du bien non renseigné');
  else if(!ty.length)add('Type','miss',true,20,'types recherchés non renseignés');
  else if(inList(b.type,ty))add('Type','ok',true,20,b.type);
  else if(TRANK[b.type]&&ty.some(t=>TRANK[t]&&TRANK[b.type]===TRANK[t]+1))add('Type','part',true,20,b.type+' : une pièce de plus que demandé');
  else add('Type','ko',true,20,b.type+' non recherché');
  if(num(p.surfMin)){
    if(!num(b.surface))add('Surface','miss',true,10,'surface du bien non renseignée');
    else if(num(b.surface)>=num(p.surfMin))add('Surface','ok',true,10,b.surface+' m² pour '+p.surfMin+' min');
    else if(num(b.surface)>=num(p.surfMin)*.9)add('Surface','part',true,10,b.surface+' m² pour '+p.surfMin+' min');
    else add('Surface','ko',true,10,b.surface+' m² pour '+p.surfMin+' min');
  }
  if(num(p.chambresMin)){
    if(!has(b.chambres))add('Chambres','miss',true,10,'nombre de chambres non renseigné');
    else add('Chambres',num(b.chambres)>=num(p.chambresMin)?'ok':'ko',true,10,num(b.chambres)+' pour '+p.chambresMin+' min');
  }
  if(!vente){
    if(p.meuble==='Meublé'||p.meuble==='Non meublé'){if(!b.meuble)add('Meublé','miss',true,5,'meublé ou non : non précisé');else add('Meublé',b.meuble===p.meuble?'ok':'ko',true,5,b.meuble+' (souhaite : '+p.meuble.toLowerCase()+')')}
    if(p.duree&&p.duree!=='Indifférent'){if(!b.duree)add('Bail','miss',true,5,'type de bail non précisé');else add('Bail',b.duree===p.duree?'ok':'ko',true,5,b.duree)}
    if(p.emmenagement){if(!b.dispo)add('Disponibilité','miss',false,5,'date de disponibilité non renseignée');else add('Disponibilité',b.dispo<=addDays(p.emmenagement,15)?'ok':b.dispo<=addDays(p.emmenagement,45)?'part':'ko',false,5,'libre le '+fmtD(b.dispo)+', souhaité le '+fmtD(p.emmenagement))}
  }else{
    if(p.travaux){if(!b.etat)add('Travaux','miss',true,8,'état du bien non renseigné');else add('Travaux',(ETAT_LVL[b.etat]??0)<=(TRAV_LVL[p.travaux]??3)?'ok':'ko',true,8,b.etat+' (accepte : '+p.travaux.toLowerCase()+')')}
    if(p.occupation==='Libre'||p.occupation==='Loué'){if(!b.occupation)add('Occupation','miss',true,5,'bien libre ou loué : non précisé');else add('Occupation',b.occupation===p.occupation?'ok':'ko',true,5,b.occupation)}
    if(num(p.rendement)){
      if(!num(b.loyerActuel)||!num(b.prix))add('Rendement','miss',true,8,'loyer du bien non renseigné, rendement non calculable');
      else{const r=num(b.loyerActuel)*12/num(b.prix)*100;add('Rendement',r>=num(p.rendement)?'ok':r>=num(p.rendement)*.9?'part':'ko',true,8,r.toFixed(1).replace('.',',')+' % brut pour '+p.rendement+' % min')}
    }
  }
  const eq=arr(b.equip);
  for(const t of arr(p.imperatifs)){if(!eq.length)add(t,'miss',true,4,'équipements du bien non renseignés ('+t+')');else add(t,inList(t,eq)?'ok':'ko',true,4,'critère impératif')}
  const sw=arr(p.souhaits);
  if(sw.length){const hit=sw.filter(t=>inList(t,eq));add('Souhaits '+hit.length+'/'+sw.length,hit.length===sw.length?'ok':hit.length?'part':'ko',false,8,hit.length?'présents : '+hit.join(', '):'aucun des souhaits',hit.length/sw.length)}
  let W=0,G=0;
  for(const c of C){if(c.s==='miss')continue;W+=c.w;G+=c.w*(c.s==='ok'?1:c.s==='part'?(c.v??.5):0)}
  const pct=W?Math.round(G/W*100):0,ko=C.filter(c=>c.imp&&c.s==='ko'),miss=C.filter(c=>c.s==='miss');
  return {C,pct,ko,miss,ok:!ko.length,lvl:ko.length?0:pct>=85?3:pct>=65?2:1};
}
function readiness(k,p){
  let r=0;
  if(k==='location'){r+=p.dossier==='Complet'?1:p.dossier==='Incomplet'?.4:0;if(['Garant physique','Visale','Garantie bancaire / autre'].includes(p.garantie))r+=.5}
  else{r+=p.fin==='Comptant'||p.banque==='Offre de prêt'?1.2:p.banque==='Accord de principe'?.8:p.banque==='Simulation'?.3:0;if(p.cond==='Oui')r-=.8}
  return r;
}
const prio=(k,p)=>(QR[p.qualif]?QR[p.qualif].r:1)+readiness(k,p)*.6;
function matchBien(b){
  const k=b.op==='Vente'?'vente':'location',list=[],excl=[];let ign=0;
  for(const p of D[k]){if(!isActive(k,p)||p.stop){ign++;continue}const m=evalMatch(b,p,k);(m.ok?list:excl).push({k,p,m,pr:prio(k,p)})}
  list.sort((a,c)=>c.m.lvl-a.m.lvl||c.pr-a.pr||c.m.pct-a.m.pct);
  excl.sort((a,c)=>c.m.pct-a.m.pct);
  return {k,list,excl,ign};
}
function biensFor(k,p){
  const op=k==='vente'?'Vente':'Location';
  return D.biens.filter(b=>b.op===op&&bienActive(b)).map(b=>({b,m:evalMatch(b,p,k)})).filter(x=>x.m.ok).sort((a,c)=>c.m.lvl-a.m.lvl||c.m.pct-a.m.pct);
}
const crChip=c=>`<span class="cr ${c.s}${c.imp?' imp':''}" title="${esc((c.imp?'Impératif':'Préférence')+' : '+c.det)}">${c.s==='ok'?'✓':c.s==='part'?'≈':c.s==='ko'?'✕':'?'} ${esc(c.l)}</span>`;
const LEGEND='<p class="legend">✓ respecté · ≈ partiel · ✕ non respecté · ? information manquante · cadre épais = critère impératif</p>';

/* ---------- vues ---------- */
function relChip(p){
  if(!p.relance)return '<span class="mute">—</span>';
  const T=today(),cls=p.relance<T?' late':p.relance===T?' today':'';
  return `<span class="dt${cls}">${p.relance===T?'Aujourd’hui':esc(fmtW(p.relance))}</span>`;
}
function bars(rows,fmt){
  fmt=fmt||(v=>String(v));
  if(!rows.length)return '<p class="mute">Pas encore de données.</p>';
  const max=Math.max(1,...rows.map(r=>r.v));
  return `<div class="bars">${rows.map(r=>`<div class="br" title="${esc(r.l+' : '+fmt(r.v)+(r.sub?' ('+r.sub+')':''))}"><span class="bl">${esc(r.l)}</span><span class="bt"><i style="width:${(r.v/max*100).toFixed(1)}%"></i></span><span class="bv">${esc(fmt(r.v))}</span></div>`).join('')}</div>`;
}
function countBy(items,fn){const m=new Map();for(const it of items)for(const v of arr(fn(it))){if(!has(v))continue;const key=String(v).trim();m.set(key,(m.get(key)||0)+1)}return [...m.entries()].map(([l,v])=>({l,v})).sort((a,c)=>c.v-a.v)}
function qbar(list,label){
  const cnt=QUAL.map(q=>({q,v:list.filter(p=>p.qualif===q.k).length})),none=list.filter(p=>!QR[p.qualif]).length;
  return `<div class="qrow"><h4>${esc(label)} · ${plural(list.length,'fiche')}</h4><div class="qbar" role="img" aria-label="${esc(label+' : '+cnt.map(x=>x.q.k+' '+x.v).join(', '))}">${cnt.filter(x=>x.v).map(x=>`<i style="flex:${x.v};--q:${x.q.c}" title="${esc(x.q.k+' : '+x.v)}"></i>`).join('')}</div><ul class="qleg">${cnt.map(x=>`<li title="${esc(x.q.d)}">${qdot(x.q.k)} ${esc(x.q.k)} <small class="mute">(${esc(x.q.s)})</small> <b>${x.v}</b></li>`).join('')}${none?`<li>Non qualifié <b>${none}</b></li>`:''}</ul></div>`;
}
function brackets(vals,edges,labels){return labels.map((l,i)=>({l,v:vals.filter(v=>v>=edges[i]&&v<edges[i+1]).length}))}

function vTableau(){
  const el=$('#v-tableau');
  if(!ready.location||!ready.vente){el.innerHTML='<p class="empty">Chargement des fiches…</p>';return}
  const T=today(),A={location:D.location.filter(p=>isActive('location',p)),vente:D.vente.filter(p=>isActive('vente',p))};
  const all=[...A.location.map(p=>({k:'location',p})),...A.vente.map(p=>({k:'vente',p}))];
  const due=all.filter(x=>!x.p.stop&&x.p.relance&&x.p.relance<=T).sort((a,c)=>a.p.relance.localeCompare(c.p.relance));
  const urg=k=>A[k].filter(p=>p.qualif==='Urgent').length;
  const visites=all.filter(x=>x.p.statut==='Visite programmée');
  const purge=[...D.location,...D.vente].filter(p=>!p.anon&&retEnd(p)<T).length;
  const bL=A.location.map(p=>num(p.budget)).filter(Boolean),bV=A.vente.map(p=>num(p.budget)).filter(Boolean);
  const sect=countBy(all,x=>x.p.secteurs).slice(0,8).map(r=>({...r,sub:'secteur principal'}));
  const alt=countBy(all,x=>x.p.secteursAlt);
  const rep=QUAL.map(q=>({q,v:all.filter(x=>(x.p.qualif||'Non défini')===q.k).length})),repMax=Math.max(1,...rep.map(x=>x.v));
  el.innerHTML=`<h2 class="vt">Mes prospects immobiliers</h2>
  ${purge?`<p class="warnbox" style="display:block;margin:0 0 14px">${plural(purge,'fiche à supprimer ou à actualiser','fiches à supprimer ou à actualiser')} (plus de ${esc(S.retention)} mois sans contact). <a href="#rgpd" class="lnk">Voir dans Paramètres et confidentialité</a></p>`:''}
  <div class="tiles">
    <a class="tile" href="#location" style="text-decoration:none;color:inherit"><span>Prospects location</span><b>${A.location.length}</b><small>dont ${plural(urg('location'),'recherche urgente','recherches urgentes')}</small></a>
    <a class="tile" href="#vente" style="text-decoration:none;color:inherit"><span>Prospects acheteurs</span><b>${A.vente.length}</b><small>dont ${plural(urg('vente'),'recherche urgente','recherches urgentes')}</small></a>
    <a class="tile${due.length?' alert':''}" href="#relances" style="text-decoration:none;color:inherit"><span>Relances à effectuer</span><b>${due.length}</b><small>aujourd’hui et en retard</small></a>
    <div class="tile"><span>Visites programmées</span><b>${visites.length}</b><small>${visites.length?esc(visites.slice(0,3).map(x=>name(x.p)).join(', ')):'aucune pour l’instant'}</small></div>
  </div>
  <div class="dgrid">
    <section class="panelc"><h3>Répartition des recherches en cours</h3><p class="lead">Selon le délai de recherche.</p><div class="bars">${rep.map(x=>`<div class="br" title="${esc(x.q.k+' : '+x.v)}"><span class="bl">${esc(x.q.k==='Urgent'?'Urgentes':x.q.k)}</span><span class="bt"><i style="width:${(x.v/repMax*100).toFixed(1)}%;background:${x.q.c}"></i></span><span class="bv">${x.v}</span></div>`).join('')}</div></section>
    <section class="panelc"><h3>Trouver des prospects pour un nouveau bien</h3><p class="lead">Saisis le bien : l’outil liste aussitôt les personnes à appeler.</p>${ro?'':'<button class="b pri" type="button" data-newb>+ Nouveau bien</button>'} <a class="b" href="#biens">Voir les biens</a></section>
    <section class="panelc"><h3>Relances à effectuer</h3><p class="lead">${due.length?'Les plus anciennes d’abord.':'Rien à relancer aujourd’hui.'}</p>${due.slice(0,7).map(x=>`<div class="row" role="button" tabindex="0" data-k="${x.k}" data-id="${esc(x.p.id)}" data-seg="hist"><time class="${x.p.relance<T?'late':'today'}">${esc(fmtW(x.p.relance))}</time><div>${qdot(x.p.qualif)}<span class="kd" data-k="${x.k}">${KL[x.k]}</span><b>${esc(name(x.p))}</b><span class="ac">${esc(x.p.tel||'')}</span></div></div>`).join('')}${due.length>7?'<p><a href="#relances" class="lnk">Voir toutes les relances</a></p>':''}</section>
  </div>
  <details class="adv"><summary>Statistiques détaillées</summary><div class="dgrid" style="margin-top:6px">
    <section class="panelc"><h3>Budgets recherchés · location</h3><p class="lead">${bL.length?'Médiane '+eur(median(bL))+' par mois, charges comprises.':'Aucun budget renseigné.'}</p>${bL.length?bars(brackets(bL,[0,500,700,900,1200,Infinity],['Moins de 500 €','500 à 700 €','700 à 900 €','900 à 1 200 €','1 200 € et plus'])):''}</section>
    <section class="panelc"><h3>Budgets recherchés · achat</h3><p class="lead">${bV.length?'Médiane '+keur(median(bV))+', frais inclus.':'Aucun budget renseigné.'}</p>${bV.length?bars(brackets(bV,[0,150e3,250e3,400e3,600e3,Infinity],['Moins de 150 k€','150 à 250 k€','250 à 400 k€','400 à 600 k€','600 k€ et plus'])):''}</section>
    <section class="panelc"><h3>Secteurs les plus demandés</h3><p class="lead">Secteurs principaux des recherches en cours${alt.length?' ; '+alt.slice(0,3).map(a=>a.l).join(', ')+' reviennent aussi en secteur accepté':''}.</p>${bars(sect)}</section>
    <section class="panelc"><h3>Types de bien demandés</h3><div class="two-col"><div><p class="lead">Location</p>${bars(countBy(A.location,p=>p.types).slice(0,6))}</div><div><p class="lead">Achat</p>${bars(countBy(A.vente,p=>p.types).slice(0,6))}</div></div></section>
    <section class="panelc"><h3>Origine des contacts</h3><p class="lead">Toutes fiches confondues.</p>${bars(countBy([...D.location,...D.vente].filter(p=>!p.anon),p=>p.origine).slice(0,7))}</section>
  </div></details>`;
}

function filterFields(k){
  const st=O.st,ty=k==='location'?O.typesL:O.typesV;
  return [['statut','Statut',st],['type','Type de bien',ty],['secteur','Secteur',allSecteurs()],['origine','Origine',O.origine],['ready',k==='location'?'Dossier locatif':'Démarches bancaires',k==='location'?O.dossier:O.banque]];
}
function vListPanel(){
  const k=kind,f=F[k],sel=(key,lab,opts)=>`<label>${esc(lab)}<select data-ff="${key}"><option value="">Tous</option>${opts.map(o=>`<option${o===f[key]?' selected':''}>${esc(o)}</option>`).join('')}</select></label>`;
  const fields=fieldsOf(SPEC[k]).filter(x=>x[2]!=='qual');
  $('#fpanel').innerHTML=`<div class="fgrid">
    ${filterFields(k).map(([key,lab,o])=>sel(key,lab,o)).join('')}
    <label>Budget au moins (€)<input type="number" inputmode="decimal" data-ff="bmin" value="${esc(f.bmin)}"></label>
    <label>Budget au plus (€)<input type="number" inputmode="decimal" data-ff="bmax" value="${esc(f.bmax)}"></label>
    <label>Relance<select data-ff="relance">${[['','Toutes'],['late','En retard'],['today','Aujourd’hui'],['week','7 prochains jours'],['none','Sans relance prévue']].map(([v,l])=>`<option value="${v}"${v===f.relance?' selected':''}>${l}</option>`).join('')}</select></label>
    <label>Opposition<select data-ff="stop">${[['hide','Masquer « ne plus contacter »'],['show','Inclure'],['only','Uniquement']].map(([v,l])=>`<option value="${v}"${v===f.stop?' selected':''}>${l}</option>`).join('')}</select></label>
    <label class="ck" style="align-self:end;min-height:44px"><input type="checkbox" data-ff="dup"${f.dup?' checked':''}> <span>Doublons potentiels</span></label>
  </div>
  ${f.extra.map((c,i)=>{const t=(fields.find(x=>x[0]===c.k)||[])[2];const ops=t==='number'||t==='date'?[['ge','≥'],['le','≤'],['egal','='],['vide','est vide'],['nonvide','est renseigné']]:[['contient','contient'],['egal','est égal à'],['vide','est vide'],['nonvide','est renseigné']];
    return `<div class="xrow"><label>Critère<select data-x="${i}" data-xp="k"><option value="">Choisir une information…</option>${fields.map(x=>`<option value="${x[0]}"${x[0]===c.k?' selected':''}>${esc(x[1])}</option>`).join('')}</select></label>
    <label>Condition<select data-x="${i}" data-xp="op">${ops.map(([v,l])=>`<option value="${v}"${v===c.op?' selected':''}>${l}</option>`).join('')}</select></label>
    <label>Valeur<input type="${t==='date'?'date':t==='number'?'number':'text'}" data-x="${i}" data-xp="v" value="${esc(c.v||'')}"${c.op==='vide'||c.op==='nonvide'?' disabled':''}></label>
    <button class="b sm ghost" type="button" data-xdel="${i}" aria-label="Retirer ce critère">Retirer</button></div>`}).join('')}
  <div class="fact"><button class="b sm" type="button" id="fadd">+ Critère sur une autre information</button><button class="b sm ghost" type="button" id="fclear">Effacer les filtres</button></div>`;
}
function condOk(v,c,t){
  const isA=Array.isArray(v),vs=isA?v.join(' '):v;
  switch(c.op){
    case 'vide':return !has(v);
    case 'nonvide':return has(v);
    case 'egal':return t==='number'?num(v)===num(c.v):isA?inList(c.v,v):norm(vs)===norm(c.v);
    case 'ge':return has(v)&&(t==='date'?v>=c.v:num(v)>=num(c.v));
    case 'le':return has(v)&&(t==='date'?v<=c.v:num(v)<=num(c.v));
    default:return norm(vs).includes(norm(c.v));
  }
}
const textOf=p=>Object.entries(p).filter(([key])=>key!=='hist'&&key!=='id'&&key[0]!=='_').map(([,v])=>Array.isArray(v)?v.join(' '):v).join(' ')+' '+arr(p.hist).map(h=>(h.txt||'')+' '+(h.t||'')).join(' ');
function nFilters(f){return ['statut','type','secteur','bmin','bmax','origine','ready','relance'].filter(x=>has(f[x])).length+(f.stop!=='hide'?1:0)+(f.dup?1:0)+f.extra.filter(c=>c.k).length+f.qual.length}
function filterList(k){
  const f=F[k],T=today(),q=norm(f.q),types=Object.fromEntries(fieldsOf(SPEC[k]).map(x=>[x[0],x[2]]));
  return D[k].filter(p=>{
    if(p.anon)return false;
    if(f.qual.length&&!f.qual.includes(p.qualif))return false;
    if(!f.statut&&!isActive(k,p))return false;
    if(f.statut&&p.statut!==f.statut)return false;
    if(f.type&&!inList(f.type,p.types))return false;
    if(f.secteur&&!inList(f.secteur,[...arr(p.secteurs),...arr(p.secteursAlt)]))return false;
    if(has(f.bmin)&&num(p.budget)<num(f.bmin))return false;
    if(has(f.bmax)&&(!num(p.budget)||num(p.budget)>num(f.bmax)))return false;
    if(f.origine&&p.origine!==f.origine)return false;
    if(f.ready&&(k==='location'?p.dossier:p.banque)!==f.ready)return false;
    const r=p.relance;
    if(f.relance==='late'&&!(r&&r<T))return false;
    if(f.relance==='today'&&r!==T)return false;
    if(f.relance==='week'&&!(r&&r>=T&&r<=addDays(T,7)))return false;
    if(f.relance==='none'&&r)return false;
    if(f.stop==='hide'&&p.stop)return false;
    if(f.stop==='only'&&!p.stop)return false;
    if(f.dup&&!dupsOf(k,p).length)return false;
    for(const c of f.extra)if(c.k&&!condOk(p[c.k],c,types[c.k]))return false;
    if(q&&!norm(textOf(p)).includes(q))return false;
    return true;
  });
}
function sortList(k,a){
  const f=F[k],by={
    prio:(x,y)=>prio(k,y)-prio(k,x)||(x.relance||'9999').localeCompare(y.relance||'9999'),
    relance:(x,y)=>(x.relance||'9999').localeCompare(y.relance||'9999'),
    recent:(x,y)=>(y.entree||'').localeCompare(x.entree||''),
    budget:(x,y)=>num(y.budget)-num(x.budget),
    nom:(x,y)=>name(x).localeCompare(name(y),'fr')};
  a.sort(by[f.sort]||by.prio);
  a.sort((x,y)=>isActive(k,y)-isActive(k,x));
  return a;
}
function vList(){
  const k=kind,f=F[k];
  $('#lt').textContent=k==='location'?'Prospects location':'Prospects acheteurs';
  $('#quals').innerHTML=QUAL.map(q=>{const n=D[k].filter(p=>p.qualif===q.k&&!p.anon).length;return `<button type="button" class="qc" data-q="${esc(q.k)}" aria-pressed="${f.qual.includes(q.k)}" style="--q:${q.c}"><span class="qd"></span><span><b>${esc(q.k)}</b><small>${esc(q.d)}</small></span><em>${n}</em></button>`}).join('');
  if($('#q').value!==f.q)$('#q').value=f.q;
  $('#sort').value=f.sort;
  $('#addP').hidden=ro;
  vListBody();
}
function vListBody(){
  const k=kind,f=F[k],el=$('#plist'),n=nFilters(f);
  $('#fcount').textContent=n||'';
  if(!ready[k]){el.innerHTML='<p class="empty">Chargement des fiches…</p>';$('#meta').textContent='';return}
  const a=sortList(k,filterList(k)),T=today();
  const inact=D[k].filter(p=>!isActive(k,p)).length;
  $('#meta').textContent=plural(a.length,'prospect')+' affiché'+(a.length>1?'s':'')+(!f.qual.length&&inact?' · '+plural(inact,'recherche terminée masquée','recherches terminées masquées'):'')+(n?' · filtres actifs':'');
  if(!D[k].length){el.innerHTML=`<div class="empty"><p style="margin:0">Aucun prospect ${k} pour l’instant.</p>${ro?'':'<button class="b pri" type="button" data-new>+ Ajouter un prospect</button>'}</div>`;return}
  if(!a.length){el.innerHTML='<div class="empty"><p style="margin:0">Aucune fiche ne correspond à ces critères.</p><button class="b" type="button" id="fclear2">Effacer les filtres</button></div>';return}
  el.innerHTML=`<table class="pt stack"><thead><tr><th>Délai</th><th>Prospect</th><th>Contact</th><th class="n">Budget</th><th>Recherche</th><th>Statut</th><th>Relance</th><th class="n">Biens</th></tr></thead><tbody>${a.map(p=>{
    const nb=isActive(k,p)&&!p.stop?biensFor(k,p).length:0,d=dupsOf(k,p).length,seen=arr(p.hist).filter(e=>e.bien).length;
    const sub2=k==='location'?(p.dossier?'Dossier '+p.dossier.toLowerCase():''):(p.fin==='Comptant'?'Comptant':p.banque||'');
    return `<tr class="${isActive(k,p)?'':'off'}" data-k="${k}" data-id="${esc(p.id)}" tabindex="0">
    <td data-l="Délai">${qdot(p.qualif)} <b>${esc(p.qualif||'Non défini')}</b>${QR[p.qualif]?`<small>${esc(QR[p.qualif].s)}</small>`:''}</td>
    <td data-l="Prospect"><span class="nm">${esc(name(p))}</span>${p.exemple?'<span class="tg ex">Exemple</span>':''}${d?'<span class="tg dup">Doublon ?</span>':''}${p.stop?'<span class="tg stop">Ne plus contacter</span>':!okAny(p)?'<span class="tg">Sans autorisation de contact</span>':''}<small>${esc([p.origine,p.entree&&'entré le '+fmtD(p.entree)].filter(Boolean).join(' · '))}</small></td>
    <td data-l="Contact">${esc(p.tel||'')}<small>${esc(p.email||'')}</small></td>
    <td data-l="Budget" class="n">${esc(k==='location'?(eur(p.budget)?eur(p.budget)+'/mois':'—'):(keur(p.budget)||'—'))}<small>${esc(sub2)}</small></td>
    <td data-l="Recherche">${esc(arr(p.types).join(', ')||'—')}<small>${esc(arr(p.secteurs).join(', '))}</small></td>
    <td data-l="Statut">${esc(p.statut||'—')}<small>${esc(seen?plural(seen,'bien proposé','biens proposés'):'')}</small></td>
    <td data-l="Relance">${relChip(p)}</td>
    <td data-l="Biens compatibles" class="n">${nb?`<span class="mb" title="${plural(nb,'bien compatible','biens compatibles')}">${nb}</span>`:'<span class="mute">0</span>'}</td></tr>`}).join('')}</tbody></table>`;
}

function vBiens(){
  const el=$('#blist'),q=norm(FB.q);
  $('#addB').hidden=ro;
  if(!ready.biens){el.innerHTML='<p class="empty">Chargement des biens…</p>';return}
  const a=D.biens.filter(b=>(!FB.op||b.op===FB.op)&&(FB.st!=='actifs'||bienActive(b))&&(!q||norm(textOf(b)).includes(q))).sort((x,y)=>bienActive(y)-bienActive(x)||(y.maj||'').localeCompare(x.maj||''));
  if(!D.biens.length){el.innerHTML=`<div class="empty"><p style="margin:0">Aucun bien enregistré. Ajoute le prochain bien qui entre en portefeuille pour voir immédiatement qui appeler.</p>${ro?'':'<button class="b pri" type="button" data-newb>+ Nouveau bien</button>'}</div>`;return}
  if(!a.length){el.innerHTML='<p class="empty">Aucun bien ne correspond.</p>';return}
  el.innerHTML=a.map(b=>{
    const r=bienActive(b)&&b.op?matchBien(b):null,hot=r?r.list.filter(x=>x.p.qualif==='Urgent').length:0,top=r?r.list.filter(x=>x.m.lvl===3).length:0;
    return `<div class="bc${bienActive(b)?'':' off'}" role="button" tabindex="0" data-b="${esc(b.id)}">
      <div class="bch"><span class="op" data-op="${esc(b.op)}">${esc(b.op||'—')}</span>${String(b.diffusion||'').startsWith('Réseau')?'<span class="tg gold">Réseau uniquement</span>':''}${b.exemple?'<span class="tg ex">Exemple</span>':''}${b.ext?'<span class="tg">duvivier-access</span>':''}<span class="stt">${esc(b.statutB||'')}</span></div>
      <h3>${esc(b.ref||b.type||'Bien sans intitulé')}</h3>
      <p class="px">${esc(b.op==='Location'?(eur(b.prix)?eur(b.prix)+' CC/mois':''):eur(b.prix))}</p>
      <p class="hd">${esc([b.type,num(b.surface)?b.surface+' m²':'',has(b.chambres)?plural(num(b.chambres),'chambre'):''].filter(Boolean).join(' · '))}</p>
      <p class="sub">${esc([b.secteur,b.etat,b.dispo&&'libre le '+fmtD(b.dispo)].filter(Boolean).join(' · '))}</p>
      ${r?`<p class="mt"><b>${r.list.length}</b> ${r.list.length>1?'prospects compatibles':'prospect compatible'}${top?` · ${top} très compatible${top>1?'s':''}`:''}${hot?` · ${hot} urgent${hot>1?'s':''}`:''}</p>`:''}</div>`}).join('');
}

function vRelances(){
  const el=$('#v-relances');
  if(!ready.location||!ready.vente){el.innerHTML='<p class="empty">Chargement des fiches…</p>';return}
  const T=today(),W=addDays(T,7),all=[];
  for(const k of KINDS)for(const p of D[k])if(isActive(k,p)&&!p.stop)all.push({k,p});
  const wr=all.filter(x=>x.p.relance).sort((a,c)=>a.p.relance.localeCompare(c.p.relance)||prio(c.k,c.p)-prio(a.k,a.p));
  const last=p=>{const h=arr(p.hist).slice().sort((a,c)=>(c.d||'').localeCompare(a.d||''))[0];return h?(h.t+(h.txt?' : '+h.txt:'')+' ('+fmtD(h.d)+')'):p.commentaires||'Aucun échange enregistré'};
  const row=(x,cls)=>`<div class="row" role="button" tabindex="0" data-k="${x.k}" data-id="${esc(x.p.id)}" data-seg="hist"><time class="${cls}">${esc(x.p.relance?fmtW(x.p.relance):'—')}</time><div>${qdot(x.p.qualif)}<span class="kd" data-k="${x.k}">${KL[x.k]}</span><b>${esc(name(x.p))}</b> <span class="mute">${esc(x.p.tel||x.p.email||'')}</span><span class="ac">${esc(last(x.p))}</span></div></div>`;
  const grp=(t,items,cls)=>items.length?`<h3>${t} <span>${items.length}</span></h3>${items.map(x=>row(x,cls)).join('')}`:'';
  const noRel=all.filter(x=>!x.p.relance&&(x.p.qualif==='Urgent'||x.p.qualif==='Court terme'));
  const html=grp('En retard',wr.filter(x=>x.p.relance<T),'late')+grp('Aujourd’hui',wr.filter(x=>x.p.relance===T),'today')+grp('7 prochains jours',wr.filter(x=>x.p.relance>T&&x.p.relance<=W),'')+grp('Plus tard',wr.filter(x=>x.p.relance>W),'')+grp('Urgents ou court terme sans relance prévue',noRel,'');
  el.innerHTML='<h2 class="vt">Relances</h2><p class="meta">Prospects en cours uniquement ; les personnes en opposition (« ne plus contacter ») n’apparaissent pas. Touche une ligne pour noter l’échange.</p>'+(html||'<p class="empty">Aucune relance prévue. Ajoute une date de prochaine relance sur une fiche pour la retrouver ici.</p>');
}

function mentionText(){
  const soc=S.societe||'notre agence',ct=S.contactRGPD||'notre agence (coordonnées sur demande)';
  return `Les informations que vous nous communiquez (identité, coordonnées, critères de recherche et, si nécessaire, éléments de votre projet) sont enregistrées par ${soc} afin de vous proposer des biens correspondant à votre recherche, à la location ou à la vente, et de suivre nos échanges. Ce traitement repose sur votre demande et sur notre intérêt légitime à vous présenter des biens adaptés.\n\nCes données sont réservées à nos collaborateurs et ne sont pas transmises à des tiers. Elles sont conservées ${num(S.retention)||36} mois à compter de votre dernier contact avec nous, puis supprimées.\n\nVous pouvez à tout moment y accéder, les rectifier, demander leur effacement ou vous opposer à être recontacté en écrivant à ${ct}. Vous pouvez aussi adresser une réclamation à la CNIL (www.cnil.fr).`;
}
function vRgpd(){
  const el=$('#v-rgpd'),T=today(),lim=addDays(T,60);
  const fiches=[];for(const k of KINDS)for(const p of D[k])if(!p.anon)fiches.push({k,p,end:retEnd(p)});
  const soon=fiches.filter(x=>x.end<=lim).sort((a,c)=>a.end.localeCompare(c.end));
  const stops=fiches.filter(x=>x.p.stop);
  const dis=admin&&!ro?'':' disabled';
  el.innerHTML=`<h2 class="vt">Paramètres et confidentialité</h2><div class="rgpd">
  <section class="panelc"><h3>Ce que la loi (RGPD) demande</h3><p>Garder le nom et le téléphone de particuliers est autorisé, à trois conditions. L’outil s’occupe du reste : les fiches sont protégées et chaque modification est tracée.</p></section>
  <section class="panelc"><h3>1. Prévenir la personne</h3><p class="lead">Quand on enregistre quelqu’un, lui dire (oralement, par SMS ou e-mail) que ses coordonnées sont gardées pour lui proposer des biens. Texte prêt à envoyer :</p>
    <div class="mention" id="mention">${esc(mentionText())}</div><p style="margin-top:10px"><button class="b sm" type="button" id="copyMention">Copier le texte</button></p></section>
  <section class="panelc"><h3>2. Ne pas garder une fiche plus de ${esc(S.retention)} mois</h3><p class="lead">Délai compté depuis l’entrée de la personne ou son dernier contact. Voici les fiches arrivées au bout, ou qui y arrivent dans les 60 jours : les supprimer, ou les « anonymiser » (on efface le nom et les coordonnées, on garde seulement ce qu’elle cherchait pour les statistiques).</p>
    <div class="plist">${soon.length?soon.map(x=>`<div class="prow"><div class="grow">${qdot(x.p.qualif)} <button type="button" class="lnk" data-k="${x.k}" data-id="${esc(x.p.id)}">${esc(name(x.p))}</button> <span class="kd" data-k="${x.k}">${KL[x.k]}</span><small>${x.end<T?'Échéance dépassée depuis le ':'Échéance le '}${esc(fmtD(x.end))} · dernier contact à son initiative ou entrée : ${esc(fmtD(retStart(x.p)))}</small></div>${admin&&!ro?`<button class="b sm" type="button" data-anon="${x.k}/${esc(x.p.id)}">Anonymiser</button><button class="b sm danger" type="button" data-purge="${x.k}/${esc(x.p.id)}">Supprimer</button>`:''}</div>`).join(''):'<p class="mute">Aucune fiche n’arrive à échéance.</p>'}</div></section>
  <section class="panelc"><h3>3. Respecter les autorisations de contact</h3><p class="lead">Sur chaque fiche, « Autorisation de contact » : cocher ce que la personne accepte (téléphone, SMS, e-mail) avec la date et la preuve de l’accord, ou « Ne plus contacter ». Sans autorisation, elle n’est pas reprise dans les listes d’appels ; avec « Ne plus contacter », elle disparaît des relances et des propositions de biens. Personnes à ne plus contacter :</p>
    ${stops.length?stops.map(x=>`<div class="prow"><div class="grow"><button type="button" class="lnk" data-k="${x.k}" data-id="${esc(x.p.id)}">${esc(name(x.p))}</button> <span class="kd" data-k="${x.k}">${KL[x.k]}</span></div></div>`).join(''):'<p class="mute">Aucune opposition enregistrée.</p>'}</section>
  <section class="panelc"><h3>Paramètres</h3>
    <div class="setg">
      <label>Durée de conservation (mois)<input type="number" min="1" id="s-retention" value="${esc(S.retention)}"${dis}></label>
      <label>Frais d’acquisition par défaut (%)<input type="number" min="0" step="0.1" id="s-frais" value="${esc(S.frais)}"${dis}></label>
      <label>Société responsable du traitement<input id="s-societe" value="${esc(S.societe)}"${dis}></label>
      <label>Contact pour exercer ses droits<input id="s-contactRGPD" value="${esc(S.contactRGPD)}" placeholder="Email ou adresse postale"${dis}></label>
      <label class="w">Secteurs proposés à la saisie (un par ligne)<textarea id="s-secteurs" rows="5"${dis}>${esc(arr(S.secteurs).join('\n'))}</textarea></label>
    </div>
    <p class="mute" style="margin-top:8px">Repère CNIL pour les prospects : 3 ans à compter de la collecte ou du dernier contact émanant du prospect. Les frais servent à comparer le prix d’un bien en vente au budget « frais inclus » des acheteurs ; chaque bien peut avoir son propre taux.</p>
    ${admin&&!ro?'<button class="b pri" type="button" id="saveS">Enregistrer les paramètres</button>':'<p class="mute">Réservé aux éditeurs.</p>'}</section>
  <details class="adv"><summary>Réglages et options avancées</summary><div class="rgpd">
  
  <section class="panelc"><h3>Accès et droits</h3>
    <p>Chaque collaborateur se connecte avec son propre compte AD'Hub. <b>Lecteur</b> : consultation seule. <b>Contributeur</b> : consulter, créer et modifier les fiches. <b>Éditeur</b> : en plus, régler les paramètres, anonymiser et purger. Les fiches sont chiffrées en base (AES-256-GCM) et chaque action est journalisée.</p>
    <p class="mute">Ton accès : ${esc(roleLabel())}.</p>
    <div id="acct"></div></section>${admin?'<section class="panelc"><h3>Comptes autorisés</h3><div id="users"><p class="mute">Chargement…</p></div></section><section class="panelc"><h3>Journal des actions</h3><p class="lead">Les 200 dernières actions : créations, modifications, suppressions, exports.</p><div id="audit"><button class="b sm" type="button" id="loadAudit">Afficher le journal</button></div></section>':''}
  <section class="panelc"><h3>Export des données</h3><p class="lead">Pour une sauvegarde ou une future intégration à AD’HUB : JSON complet (schéma v1) ou CSV par table, séparateur point-virgule.</p>
    <div class="fact"><button class="b sm" type="button" data-exp="json">Tout exporter (JSON)</button><button class="b sm" type="button" data-exp="location">Location (CSV)</button><button class="b sm" type="button" data-exp="vente">Vente (CSV)</button><button class="b sm" type="button" data-exp="biens">Biens (CSV)</button></div></section>
  <section class="panelc"><h3>Bonnes pratiques intégrées</h3><ul>
    <li>Revenus des candidats locataires : à ne renseigner que si c’est nécessaire ; aucune pièce justificative n’est stockée ici.</li>
    <li>Droit d’accès et de portabilité : bouton « Exporter » sur chaque fiche. Droit à l’effacement : « Supprimer » ou « Anonymiser ».</li>
    <li>Autorisations de contact par canal (téléphone, SMS, e-mail) avec date et preuve de l’accord ; case « Ne plus contacter ».</li>
    <li>Doublons repérés par téléphone et email pour éviter les fiches multiples d’une même personne.</li></ul></section>
  </div></details>
  </div>`;
  acctForm();if(admin)loadUsers();
}

/* ---------- formulaires ---------- */
function fieldHTML(f,v){
  const [key,lab,t,o,hint]=f,id='f_'+key,val=v[key];
  let inp;
  switch(t){
    case 'select':inp=`<select id="${id}" name="${key}"><option value="">—</option>${o.map(x=>`<option${x===val?' selected':''}>${esc(x)}</option>`).join('')}${has(val)&&!o.includes(val)?`<option selected>${esc(val)}</option>`:''}</select>`;break;
    case 'qual':inp=`<div class="qpick" role="radiogroup" aria-label="Délai de recherche">${QUAL.map(q=>`<label style="--q:${q.c}" title="${esc(q.d)}"><input type="radio" name="${key}" value="${esc(q.k)}"${q.k===val?' checked':''}><span class="qd"></span>${esc(q.k)}<small class="mute" style="font-weight:400">&nbsp;· ${esc(q.s)}</small></label>`).join('')}</div>`;break;
    case 'multi':inp=`<div class="chips" data-multi="${key}" role="group" aria-label="${esc(lab)}">${o.map(x=>`<label><input type="checkbox" value="${esc(x)}"${arr(val).includes(x)?' checked':''}><span>${esc(x)}</span></label>`).join('')}</div>`;break;
    case 'seg':inp=`<div class="segin" role="radiogroup" aria-label="${esc(lab)}">${o.map(x=>`<label><input type="radio" name="${key}" value="${esc(x)}"${x===val?' checked':''}><span>${esc(x)}</span></label>`).join('')}</div>`;break;
    case 'tags':inp=`<div class="tags" data-tags="${key}">${arr(val).map(tagHTML).join('')}<input type="text" list="dl-${o}" placeholder="Ajouter…" aria-label="${esc(lab)}" autocomplete="off" enterkeyhint="done"></div>`;break;
    case 'tag1':inp=`<input id="${id}" name="${key}" list="dl-${o}" value="${esc(val??'')}" autocomplete="off">`;break;
    case 'area':inp=`<textarea id="${id}" name="${key}" rows="3">${esc(val??'')}</textarea>`;break;
    case 'check':inp=`<label class="ck"><input type="checkbox" id="${id}" name="${key}"${val?' checked':''}> <span>${esc(lab)}</span></label>`;break;
    default:inp=`<input id="${id}" name="${key}" type="${t==='number'?'number':t||'text'}"${t==='number'?' inputmode="decimal" min="0" step="any"':''} value="${esc(val??'')}">`;
  }
  const group=['multi','tags','qual','seg'].includes(t),wide=group||t==='area'||['adresse','email','ref','commentaires','notes'].includes(key);
  return `<div class="fd${wide?' w':''}" data-f="${key}">${t==='check'?'':group?`<span class="lab">${esc(lab)}</span>`:`<label for="${id}">${esc(lab)}</label>`}${inp}${hint?`<small class="hint">${esc(hint)}</small>`:''}</div>`;
}
const tagHTML=t=>`<span class="tag"><span>${esc(t)}</span><button type="button" class="tx" aria-label="Retirer ${esc(t)}">×</button></span>`;
const formP=(spec,v,extra,open)=>`<fieldset><legend>${esc(spec[0][0])}</legend>${spec[0][1].map(f=>fieldHTML(f,v)).join('')}${extra||''}</fieldset><details class="more"${open?' open':''}><summary>Compléter la fiche (facultatif)</summary>${spec.slice(1).map(([g,fs])=>`<fieldset><legend>${esc(g)}</legend>${fs.map(f=>fieldHTML(f,v)).join('')}</fieldset>`).join('')}</details>`;
const formHTML=(spec,v,extra)=>spec.map(([g,fs],i)=>`<fieldset><legend>${esc(g)}</legend>${fs.map(f=>fieldHTML(f,v)).join('')}${i===0&&extra?extra:''}</fieldset>`).join('');
function collect(form,spec){
  const o={};
  for(const [key,,t] of fieldsOf(spec)){
    if(t==='multi')o[key]=$$(`[data-multi="${key}"] input:checked`,form).map(i=>i.value);
    else if(t==='tags'){const box=$(`[data-tags="${key}"]`,form),pend=$('input',box).value.trim(),list=$$('.tag>span',box).map(s=>s.textContent);if(pend&&!inList(pend,list))list.push(pend);o[key]=list}
    else if(t==='qual'||t==='seg'){const r=$(`input[name="${key}"]:checked`,form);o[key]=r?r.value:null}
    else if(t==='check')o[key]=!!($(`[name="${key}"]`,form)||{}).checked;
    else{const el=$(`[name="${key}"]`,form);if(!el)continue;let v=el.value.trim();if(t==='number')v=v===''?null:+v.replace(',','.');o[key]=v===''||Number.isNaN(v)?null:v}
  }
  return o;
}
function addTag(input){
  const v=input.value.replace(/,$/,'').trim();if(!v)return;
  const box=input.closest('.tags'),list=$$('.tag>span',box).map(s=>s.textContent);
  const canon=(box.dataset.tags==='secteurs'||box.dataset.tags==='secteursAlt'?allSecteurs():allCrit()).find(x=>norm(x)===norm(v))||v;
  if(!inList(canon,list))input.insertAdjacentHTML('beforebegin',tagHTML(canon));
  input.value='';box.dispatchEvent(new Event('input',{bubbles:true}));
}
function allSecteurs(){const s=new Map();for(const x of [...arr(S.secteurs),...D.location.flatMap(p=>[...arr(p.secteurs),...arr(p.secteursAlt)]),...D.vente.flatMap(p=>[...arr(p.secteurs),...arr(p.secteursAlt)]),...D.biens.map(b=>b.secteur)])if(has(x)&&!s.has(norm(x)))s.set(norm(x),String(x).trim());return [...s.values()].sort((a,c)=>a.localeCompare(c,'fr'))}
function allCrit(){const s=new Map();for(const x of [...O.crit,...D.location.flatMap(p=>[...arr(p.souhaits),...arr(p.imperatifs)]),...D.vente.flatMap(p=>[...arr(p.souhaits),...arr(p.imperatifs)]),...D.biens.flatMap(b=>arr(b.equip))])if(has(x)&&!s.has(norm(x)))s.set(norm(x),String(x).trim());return [...s.values()]}
function datalists(){$('#dl-secteurs').innerHTML=allSecteurs().map(x=>`<option value="${esc(x)}">`).join('');$('#dl-crit').innerHTML=allCrit().map(x=>`<option value="${esc(x)}">`).join('')}

/* ---------- tiroir ---------- */
function openSheet({kick,title,segs,body,foot,two}){
  $('#shK').textContent=kick||'';$('#shT').textContent=title;
  $('#panel').classList.toggle('two',!!two);
  $('#seg').innerHTML=(segs||[]).map(([k,l])=>`<button type="button" role="tab" data-seg-to="${k}" aria-selected="false">${l}</button>`).join('');
  $('#seg').hidden=!segs||!segs.length;
  $('#sb').innerHTML=body;$('#sf').innerHTML=foot||'';
  $('#sheet').hidden=false;$('#sb').scrollTop=0;document.body.classList.add('lock');
}
function showSeg(k){
  if(!cur)return;cur.seg=k;
  for(const b of $$('#seg button'))b.setAttribute('aria-selected',String(b.dataset.segTo===k));
  for(const p of $$('#sb .pane'))p.hidden=p.dataset.pane!==k;
  $('#sf').hidden=cur.type==='p'&&k!=='fiche';
}
function closeSheet(){$('#sheet').hidden=true;document.body.classList.remove('lock');cur=null;clearTimeout(liveT)}
function errMsg(m){const e=$('#ferr');if(e){e.textContent=m;e.hidden=!m;if(m)e.scrollIntoView({block:'nearest'})}}

function openP(k,id,seg){
  const p=id?getP(k,id):null;if(id&&!p)return;
  cur={type:'p',k,id,seg:seg||'fiche',dupOk:false,del:false};
  const v=p||{entree:today(),statut:'En recherche',qualif:'Non défini'};
  const nH=p?arr(p.hist).length:0,nB=p&&isActive(k,p)&&!p.stop?biensFor(k,p).length:0;
  const segs=p?[['fiche','Fiche'],['hist','Historique'+(nH?' ('+nH+')':'')],['biens','Biens compatibles'+(nB?' ('+nB+')':'')]]:null;
  const sum=p?`<div class="sum">${qdot(p.qualif)} <b>${esc(p.qualif||'Non défini')}</b>${p.statut?`<span>${esc(p.statut)}</span>`:''}${p.tel?`<a href="tel:${esc(normTel(p.tel)||p.tel)}">${esc(p.tel)}</a>`:''}${p.email?`<a href="mailto:${esc(p.email)}">${esc(p.email)}</a>`:''}${p.stop?'<span class="tg stop">Ne plus contacter</span>':''}<span class="mute">Conservation jusqu’au ${esc(fmtD(retEnd(p)))}</span></div>`:'';
  const foot=ro?'<span class="sp"></span><button class="b" type="button" data-close>Fermer</button>'
    :`${p?'<button class="b ghost danger" type="button" id="delP">Supprimer</button>':''}<span class="sp"></span><button class="b ghost cancel" type="button" data-close>Annuler</button><button class="b pri" type="button" id="saveP">Enregistrer</button>`;
  openSheet({kick:p?'Prospect '+KL[k].toLowerCase():'Nouveau prospect',title:p?name(p):KL[k],segs,foot,
    body:`<div class="pane" data-pane="fiche">${sum}<p class="err" id="ferr" hidden></p><form id="pform" novalidate>${formP(SPEC[k],v,'<div class="warnbox" id="dupw" hidden></div>',!!p)}</form>${p?`<div class="hadd"><b>Droits de la personne</b><p class="mute" style="margin:0;font-size:14px">Accès et portabilité : exporter la fiche complète. Effacement : supprimer la fiche${admin&&!ro?' ou l’anonymiser':''}.</p><div class="hrow" style="justify-content:flex-start"><button class="b sm" type="button" id="expP" style="flex:none">Exporter la fiche</button>${admin&&!ro?'<button class="b sm" type="button" id="anonP" style="flex:none">Anonymiser</button>':''}</div></div>`:''}</div>`
      +(p?`<div class="pane" data-pane="hist">${histForm(k,p)}<div id="hlist"></div></div><div class="pane" data-pane="biens" id="pbiens"></div>`:'')});
  if(p){renderHist();renderPBiens()}
  if(ro)for(const el of $$('#pform input,#pform select,#pform textarea,#pform button'))el.disabled=true;
  checkDup();
  showSeg(p?cur.seg:'fiche');
  if(!p)setTimeout(()=>{const f=$('#f_prenom');if(f)f.focus()},40);
}
function histForm(k,p){
  if(ro)return '';
  const op=k==='vente'?'Vente':'Location',biens=D.biens.filter(b=>b.op===op);
  return `<form class="hadd" id="hadd"><div class="hrow"><select name="t" aria-label="Type d’échange">${O.histT.map(t=>`<option>${t}</option>`).join('')}</select><input type="date" name="d" value="${today()}" aria-label="Date de l’échange"></div>
  <select name="bien" aria-label="Bien concerné"><option value="">Aucun bien concerné</option>${biens.map(b=>`<option value="${esc(b.id)}">${esc(bienLabel(b))}</option>`).join('')}</select>
  <textarea name="txt" rows="2" placeholder="Résumé de l’échange" aria-label="Résumé de l’échange"></textarea>
  <label class="ck"><input type="checkbox" name="in"> <span>À l’initiative du prospect (appel entrant, demande, réponse)</span></label>
  <div class="hrow"><label class="relf">Prochaine relance<input type="date" name="rel" value="${esc(p.relance||'')}"></label><button class="b pri sm" type="submit">Ajouter à l’historique</button></div></form>`;
}
function renderHist(){
  if(!cur||cur.type!=='p'||!cur.id)return;
  const p=getP(cur.k,cur.id),el=$('#hlist');if(!p||!el)return;
  const h=arr(p.hist).slice().sort((a,c)=>(c.d||'').localeCompare(a.d||'')||(c.ts||0)-(a.ts||0));
  const seen=new Map();for(const e of h.slice().reverse())if(e.bien)seen.set(e.bien,e);
  el.innerHTML=(seen.size?`<h3 class="h3">Biens déjà proposés ou visités</h3><ul class="pv">${[...seen.values()].map(e=>{const b=D.biens.find(x=>x.id===e.bien);return `<li>${b?`<button type="button" class="lnk" data-b="${esc(b.id)}">${esc(bienLabel(b))}</button>`:'Bien supprimé'} · ${esc(e.t.toLowerCase())} le ${esc(fmtD(e.d))}</li>`}).join('')}</ul>`:'')
    +'<h3 class="h3">Historique des échanges</h3>'+(h.length?`<ol class="tl">${h.map(e=>{const b=e.bien?D.biens.find(x=>x.id===e.bien):null;return `<li><time>${esc(fmtD(e.d))}</time><div><b>${esc(e.t)}</b>${e.in?'<span class="tg">à son initiative</span>':''}${e.bien?` · ${b?`<button type="button" class="lnk" data-b="${esc(b.id)}">${esc(bienLabel(b))}</button>`:'bien supprimé'}`:''}${e.txt?`<p>${esc(e.txt)}</p>`:''}${e.by?`<small class="by" data-uid="${esc(e.by)}"></small>`:''}</div></li>`}).join('')}</ol>`:'<p class="mute">Aucun échange enregistré.</p>');
  fillNames(el);
}
function renderPBiens(){
  if(!cur||cur.type!=='p'||!cur.id)return;
  const k=cur.k,p=getP(k,cur.id),el=$('#pbiens');if(!p||!el)return;
  if(!isActive(k,p)||p.stop){el.innerHTML='<p class="mute">Prospect inactif ou en opposition : pas de rapprochement.</p>';return}
  const r=biensFor(k,p),prop=new Set(arr(p.hist).filter(e=>e.bien).map(e=>e.bien));
  el.innerHTML=(r.length?LEGEND+r.map(x=>`<div class="res"><div class="rh"><span class="op" data-op="${esc(x.b.op)}">${esc(x.b.op)}</span><button type="button" class="lnk" data-b="${esc(x.b.id)}">${esc(x.b.ref||x.b.type||'Bien')}</button><span class="pct">${x.m.pct} %</span></div><p class="rc">${esc(bienLabel(x.b))} · ${LVL[x.m.lvl]}</p><div class="crs">${x.m.C.map(crChip).join('')}</div>${x.m.miss.length?`<p class="miss">À vérifier : ${esc(x.m.miss.map(c=>c.det).join(' ; '))}</p>`:''}<div class="ra">${prop.has(x.b.id)?'<span class="done">Déjà proposé</span>':ro?'':`<button class="b sm" type="button" data-prop="${esc(cur.id)}" data-pk="${k}" data-pb="${esc(x.b.id)}">Marquer comme proposé</button>`}</div></div>`).join(''):'<p class="mute">Aucun bien du portefeuille ne correspond pour l’instant. Dès qu’un bien compatible est ajouté dans « Biens et matching », il apparaît ici.</p>');
}
function fillNames(root){for(const e of $$('[data-uid]',root)){const n=USERS[e.dataset.uid];if(n)e.textContent='par '+n}}
function checkDup(){
  if(!cur||cur.type!=='p')return;const box=$('#dupw'),form=$('#pform');if(!box||!form)return;
  const d=dupsOf(cur.k,{id:cur.id,tel:$('[name=tel]',form).value,email:$('[name=email]',form).value});
  box.hidden=!d.length;
  box.innerHTML=d.length?'Ce téléphone ou cet email existe déjà : '+d.map(x=>{const o=getP(x.k,x.id);return o?`<button type="button" class="lnk" data-k="${x.k}" data-id="${esc(x.id)}">${esc(name(o))} (${KL[x.k]})</button>`:''}).join(', ')+'.':'';
}

let liveT=0;
function openBien(id){
  const b=id?D.biens.find(x=>x.id===id):null;if(id&&!b)return;
  cur={type:'b',id,seg:b?'match':'form',del:false};
  const v=b||{op:'Location',statutB:'Disponible',diffusion:O.diffusion[0],dispo:today()};
  const ext=!!(b&&b.ext);
  const foot=ro||ext?`${ext&&b.extUrl?`<a class="b ghost" href="${esc(b.extUrl)}" target="_blank" rel="noopener">Voir sur duvivier-access.fr</a>`:''}<span class="sp"></span><button class="b" type="button" data-close>Fermer</button>`
    :`${b?'<button class="b ghost danger" type="button" id="delB">Supprimer</button>':''}<span class="sp"></span><button class="b ghost cancel" type="button" data-close>Annuler</button><button class="b pri" type="button" id="saveB">Enregistrer le bien</button>`;
  openSheet({kick:ext?'Bien de duvivier-access.fr · à modifier sur le site':b?'Bien en portefeuille':'Nouveau bien',title:b?(b.ref||b.type||'Bien'):'Nouveau bien',two:true,foot,
    segs:[['form','Fiche du bien'],['match','Prospects compatibles']],
    body:`<div class="panes"><div class="pane" data-pane="form"><p class="err" id="ferr" hidden></p><form id="bform" novalidate>${formHTML(bienSpec(v.op),v)}</form></div><div class="pane mres" data-pane="match" id="mres"></div></div>`});
  if(ro||ext)for(const el of $$('#bform input,#bform select,#bform textarea,#bform button'))el.disabled=true;
  showSeg(cur.seg);liveMatch();
}
function curBien(){const form=$('#bform');if(!form)return null;const op=($('input[name=op]:checked',form)||{}).value||'Location';return collect(form,bienSpec(op))}
function liveMatch(){
  if(!cur||cur.type!=='b')return;
  const b=curBien(),el=$('#mres');if(!b||!el)return;
  if(!b.op){el.innerHTML='<p class="mute">Choisis Location ou Vente pour lancer le rapprochement.</p>';return}
  const r=matchBien(b),prop=PROP.get(cur.id)||[];
  const segB=$('#seg [data-seg-to=match]');if(segB)segB.textContent='Prospects compatibles ('+r.list.length+')';
  const row=x=>{const p=x.p,m=x.m,done=prop.find(e=>e.id===p.id&&e.k===x.k);
    return `<div class="res"><div class="rh">${qdot(p.qualif)}<button type="button" class="lnk" data-k="${x.k}" data-id="${esc(p.id)}">${esc(name(p))}</button><span class="pct">${m.pct} %</span></div>
    <p class="rc">${okAny(p)?'':'<span class="tg stop">Sans autorisation de contact</span> '}${esc([okAny(p)?'accepte : '+okChan(p).join(', '):'',p.tel,p.qualif,x.k==='location'?(p.dossier&&'dossier '+p.dossier.toLowerCase()):(p.fin==='Comptant'?'comptant':p.banque),p.cond==='Oui'?'achat conditionné à une vente':''].filter(Boolean).join(' · '))}</p>
    <div class="crs">${m.C.map(crChip).join('')}</div>${m.miss.length?`<p class="miss">À vérifier : ${esc(m.miss.map(c=>c.det).join(' ; '))}</p>`:''}
    <div class="ra">${done?`<span class="done">${esc(done.t)} le ${esc(fmtD(done.d))}</span>`:ro?'':`<button class="b sm" type="button" data-prop="${esc(p.id)}" data-pk="${x.k}">Marquer comme proposé</button>`}</div></div>`};
  const groups=[3,2,1].map(l=>{const it=r.list.filter(x=>x.m.lvl===l);return it.length?`<h4 class="lv lv${l}">${LVL[l]} <span>${it.length}</span></h4>${it.map(row).join('')}`:''}).join('');
  el.innerHTML=`<div class="mhd"><h3>${r.list.length?plural(r.list.length,'prospect compatible','prospects compatibles'):'Aucun prospect compatible'}</h3>${r.list.length?'<button class="b sm gold" type="button" id="copyCalls">Copier la liste d’appels</button>':''}<p class="mute">Classés par compatibilité puis par délai et avancement du dossier · la liste d’appels ne reprend que les personnes qui ont donné leur accord · ${plural(r.excl.length,'écarté')} · ${r.ign} recherche${r.ign>1?'s':''} terminée${r.ign>1?'s':''} ou « ne plus contacter » non prise${r.ign>1?'s':''} en compte</p></div>`
    +(r.list.length?LEGEND+groups:'<p class="mute">Aucun prospect actif ne correspond à ce bien pour l’instant.</p>')
    +(r.excl.length?`<details class="excl"><summary>Écartés (${r.excl.length})</summary>${r.excl.map(x=>`<button type="button" class="xr" data-k="${x.k}" data-id="${esc(x.p.id)}">${qdot(x.p.qualif)}<b>${esc(name(x.p))}</b><span>${esc(x.m.ko.map(c=>c.l+' : '+c.det).join(' · '))}</span></button>`).join('')}</details>`:'');
}

/* ---------- écriture ---------- */
const clean=o=>JSON.parse(JSON.stringify(o));
const strip=o=>{const x=clean(o);delete x.id;delete x._rev;delete x._by;return x};
async function api(r,body,qs){
  const opt={method:body?'POST':'GET',credentials:'same-origin',headers:{'Accept':'application/json'}};
  if(body){opt.headers['Content-Type']='application/json';opt.headers['X-CSRF-Token']=CSRF;opt.body=JSON.stringify(body)}
  let res;
  try{res=await fetch('api/index.php?r='+encodeURIComponent(r)+(qs||'')+(body?'':'&_='+Date.now()),opt)}catch(e){throw {code:'unavailable',message:'Serveur injoignable. Vérifie la connexion.'}}
  let data={};try{data=await res.json()}catch(e){}
  if(!res.ok)throw {code:res.status,message:data.error||'Erreur '+res.status};
  return data;
}
async function put(col,id,rec){
  const base=id?(D[col].find(x=>x.id===id)||{})._rev:undefined;
  const r=await api('put',{col,id:id||null,doc:strip(rec),base});
  await sync(true);return r.id;
}
async function patch(col,id,part,append){
  await api('patch',{col,id,part:strip(part||{}),append:append||undefined});
  await sync(true);
}
async function remove(col,id){await api('delete',{col,id});await sync(true)}
function fail(e){
  const c=e&&e.code;
  if(c===401){toast('Session expirée : reconnecte-toi.');showLogin();return}
  if(c===403){toast(e.message||'Ton compte n’a pas les droits pour cette action.');return}
  if(c===409){toast(e.message);closeSheet();sync(true);return}
  toast((e&&e.message)||'Enregistrement impossible pour le moment. Réessaie dans un instant.');
}
async function guard(fn){if(busy)return;busy=true;try{await fn()}catch(e){fail(e)}finally{busy=false}}

function saveP(){return guard(async()=>{
  const {k,id}=cur,o=collect($('#pform'),SPEC[k]);
  if(!o.nom&&!o.prenom&&!o.tel)return errMsg('Indique au moins un nom ou un téléphone.');
  if(o.tel&&!normTel(o.tel))return errMsg('Le numéro de téléphone semble incomplet.');
  if(o.email&&!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(o.email))return errMsg('L’adresse email semble invalide.');
  if(!id&&dupsOf(k,Object.assign({id:null},o)).length&&!cur.dupOk){cur.dupOk=true;return errMsg('Ce contact semble déjà enregistré (voir l’alerte). Clique à nouveau sur Enregistrer pour créer quand même une nouvelle fiche.')}
  const old=id?getP(k,id):null;
  if((o.okTel||o.okSms||o.okMail)&&!o.consentDate)o.consentDate=today();
  const rec=Object.assign({},old?{hist:arr(old.hist),cree:old.cree||null,by:old.by||null}:{hist:[],cree:today(),by:me||null},o,{maj:today(),v:1});
  if(old&&old.exemple)rec.exemple=true;
  await put(k,id,rec);closeSheet();toast(id?'Fiche mise à jour':'Prospect ajouté');
})}
function saveB(){return guard(async()=>{
  const b=curBien();if(!b)return;
  if(!b.op)return errMsg('Choisis Location ou Vente.');
  if(!b.ref&&!b.type)return errMsg('Indique au moins une référence ou un type de bien.');
  const old=cur.id?D.biens.find(x=>x.id===cur.id):null;
  const rec=Object.assign({},b,{maj:today(),v:1,cree:old?old.cree||null:today(),by:old?old.by||null:me||null});
  if(old&&old.exemple)rec.exemple=true;
  const id=await put('biens',cur.id,rec);cur.id=id;closeSheet();toast(old?'Bien mis à jour':'Bien enregistré');
})}
async function ensureBienSaved(){
  if(cur.id)return cur.id;
  const b=curBien();if(!b||!b.op||(!b.ref&&!b.type)){errMsg('Renseigne d’abord la fiche du bien (opération et type ou référence).');showSeg('form');return null}
  const id=await put('biens',null,Object.assign({},b,{maj:today(),cree:today(),v:1,by:me||null}));
  cur.id=id;$('#shK').textContent='Bien en portefeuille';
  if(!$('#delB')&&!ro)$('#sf').insertAdjacentHTML('afterbegin','<button class="b ghost danger" type="button" id="delB">Supprimer</button>');
  return id;
}
function markProposed(pk,pid,bid){return guard(async()=>{
  if(!bid){bid=await ensureBienSaved();if(!bid)return}
  const p=getP(pk,pid);if(!p)return;
  const b=D.biens.find(x=>x.id===bid)||curBien()||{};
  const e={id:uid(),d:today(),t:'Bien proposé',txt:bienLabel(b)||null,bien:bid,in:false,by:me||null,ts:Date.now()};
  const part={dernier:maxD(p.dernier,e.d)};
  if(!p.statut||p.statut==='En recherche')part.statut='Bien proposé';
  await patch(pk,pid,part,{hist:e});toast('Noté dans l’historique de '+name(p));
  setTimeout(()=>{liveMatch();renderPBiens();renderHist()},80);
})}
function addHist(form){return guard(async()=>{
  const {k,id}=cur,p=getP(k,id);if(!p)return;
  const fd=new FormData(form),t=String(fd.get('t')),txt=String(fd.get('txt')||'').trim(),bien=String(fd.get('bien')||'');
  if(!txt&&!bien){toast('Ajoute un résumé ou choisis un bien.');return}
  const e={id:uid(),d:String(fd.get('d')||today()),t,txt:txt||null,bien:bien||null,in:!!fd.get('in'),by:me||null,ts:Date.now()};
  const part={dernier:maxD(p.dernier,e.d)};
  if(e.in)part.contactEntrant=maxD(p.contactEntrant,e.d);
  const rel=String(fd.get('rel')||'');if(rel!==(p.relance||''))part.relance=rel||null;
  if(bien&&(!p.statut||['En recherche','Bien proposé','Visite programmée'].includes(p.statut)))part.statut=t==='Visite'?'Visite effectuée':'Bien proposé';
  await patch(k,id,part,{hist:e});
  const pf=$('#pform');
  if(pf){for(const key of ['dernier','relance','contactEntrant','statut'])if(key in part){const el=$(`[name="${key}"]`,pf);if(el)el.value=part[key]||''}}
  form.reset();$('[name=d]',form).value=today();$('[name=rel]',form).value=part.relance!==undefined?(part.relance||''):(p.relance||'');
  toast('Échange ajouté');setTimeout(renderHist,80);
})}
function delCur(){
  const btn=$(cur.type==='p'?'#delP':'#delB');if(!btn)return;
  if(!cur.del){cur.del=true;btn.textContent='Confirmer la suppression';btn.classList.remove('ghost');setTimeout(()=>{const x=$(cur&&cur.type==='p'?'#delP':'#delB');if(cur&&cur.del&&x){cur.del=false;x.textContent='Supprimer';x.classList.add('ghost')}},4000);return}
  return guard(async()=>{await remove(cur.type==='p'?cur.k:'biens',cur.id);closeSheet();toast('Supprimé')});
}
const ANON={prenom:null,nom:null,tel:null,email:null,commentaires:null,revenus:null,hist:[],okTel:false,okSms:false,okMail:false,consentDate:null,consentPreuve:null,anon:true,qualif:null,relance:null};
function anonymize(k,id){return guard(async()=>{await patch(k,id,Object.assign({},ANON,{maj:today()}));if(cur&&cur.id===id)closeSheet();toast('Fiche anonymisée')})}
let purgeArm='';
function purge(k,id,btn){if(purgeArm!==k+id){purgeArm=k+id;btn.textContent='Confirmer';setTimeout(()=>{purgeArm=''},4000);return}purgeArm='';return guard(async()=>{await remove(k,id);toast('Fiche supprimée')})}
function saveSettings(){return guard(async()=>{
  const v=id=>$('#s-'+id).value.trim();
  const next={retention:Math.max(1,num(v('retention'))||36),frais:Math.max(0,num(v('frais'))),societe:v('societe'),contactRGPD:v('contactRGPD'),secteurs:v('secteurs').split('\n').map(x=>x.trim()).filter(Boolean)};
  await api('settings',{settings:next});$('#s-retention').blur();await sync(true);toast('Paramètres enregistrés');
})}

async function removeExamples(){return guard(async()=>{for(const col of ['location','vente','biens'])for(const x of D[col].filter(y=>y.exemple))await remove(col,x.id);toast('Exemples supprimés')})}

/* ---------- export ---------- */
async function saveFile(filename,data,col,id){
  api('audit',{action:id?'export_fiche':'export',col:col||null,id:id||null,detail:filename}).catch(()=>{});
  const type=filename.endsWith('.csv')?'text/csv;charset=utf-8':'application/json;charset=utf-8';
  const url=URL.createObjectURL(new Blob([data],{type})),a=document.createElement('a');
  a.href=url;a.download=filename;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),2000);
}
function csv(col){
  const keys=col==='biens'?[...new Set([...fieldsOf(bienSpec('Location')),...fieldsOf(bienSpec('Vente'))].map(f=>f[0]))]:fieldsOf(SPEC[col]).map(f=>f[0]);
  const cols=['id',...keys,'maj'],cell=v=>{const s=Array.isArray(v)?v.join(' | '):v===true?'oui':v===false?'':String(v??'');return /[;"\n]/.test(s)?'"'+s.replace(/"/g,'""')+'"':s};
  const BL={prix:'Prix FAI (vente) ou loyer CC (location) (€)',meuble:'Meublé',duree:'Type de bail',occupation:'Occupation'};
  const lab=c=>c==='id'?'id':c==='maj'?'Mis à jour':col==='biens'?(BL[c]||([...fieldsOf(bienSpec('Vente')),...fieldsOf(bienSpec('Location'))].find(f=>f[0]===c)||[c,c])[1]):((fieldsOf(SPEC[col]).find(f=>f[0]===c)||[c,c])[1]);
  const head=cols.map(c=>cell(lab(c)));
  return '﻿'+[head.join(';'),...D[col].map(r=>cols.map(c=>cell(r[c])).join(';'))].join('\r\n');
}
function exportAll(kindExp){
  const d=today();
  if(kindExp==='json')return saveFile('prospects-export-'+d+'.json',JSON.stringify({schema:'crm-prospects',version:1,exporte:d,parametres:S,location:D.location.map(strip),vente:D.vente.map(strip),biens:D.biens.filter(b=>!b.ext).map(strip)},null,2));
  return saveFile(kindExp+'-'+d+'.csv',csv(kindExp),kindExp);
}

/* ---------- rendu global ---------- */
function roleLabel(){return ro?'lecteur, consultation seule':admin?'éditeur, accès complet':'contributeur, saisie des fiches'}
function counts(){
  const T=today();
  $('#c-location').textContent=D.location.filter(p=>isActive('location',p)).length||'';
  $('#c-vente').textContent=D.vente.filter(p=>isActive('vente',p)).length||'';
  $('#c-biens').textContent=D.biens.filter(bienActive).length||'';
  $('#c-relances').textContent=KINDS.reduce((n,k)=>n+D[k].filter(p=>isActive(k,p)&&!p.stop&&p.relance&&p.relance<=T).length,0)||'';
  $('#who').innerHTML=ME?`${esc(ME.name)} · ${esc(roleLabel())} <button type="button" class="lo" id="logout">Se déconnecter</button>`:'';
  const nEx=['location','vente','biens'].reduce((n,c)=>n+D[c].filter(x=>x.exemple).length,0),ex=$('#ex');
  ex.hidden=!nEx||ro;
  if(nEx&&!ro)ex.innerHTML=`<span>${nEx} fiches d’exemple montrent le fonctionnement (personnes fictives).</span><button class="b sm" type="button" id="rmEx">Supprimer les exemples</button>`;
}
function render(){
  for(const v of $$('.view'))v.hidden=true;
  if(view==='list'){$('#v-list').hidden=false;vList()}
  else if(view==='biens'){$('#v-biens').hidden=false;vBiens()}
  else if(view==='relances'){$('#v-relances').hidden=false;vRelances()}
  else if(view==='guide'){$('#v-guide').hidden=false}
  else if(view==='rgpd'){$('#v-rgpd').hidden=false;if(!$('#v-rgpd').contains(document.activeElement))vRgpd()}
  else{$('#v-tableau').hidden=false;vTableau()}
}
function refresh(){
  buildIdx();counts();datalists();render();
  if(cur&&cur.type==='b')liveMatch();
  if(cur&&cur.type==='p'&&cur.id){if(!getP(cur.k,cur.id)&&!busy)return closeSheet();renderHist();renderPBiens()}
}
function route(){
  const h=location.hash.slice(1);
  if(h==='location'||h==='vente'){view='list';if(kind!==h){kind=h;$('#fpanel').hidden=true;$('#fbtn').setAttribute('aria-expanded','false')}}
  else view=['biens','relances','rgpd','guide','tableau'].includes(h)?h:'tableau';
  const cv=view==='list'?kind:view;
  for(const a of $$('.tabs a')){if(a.dataset.v===cv)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current')}
  if(view==='list'&&!$('#fpanel').hidden)vListPanel();
  render();window.scrollTo(0,0);
}

/* ---------- événements ---------- */
document.addEventListener('click',e=>{
  const t=e.target;
  if(t.closest('.tx')){const tag=t.closest('.tag'),box=tag.closest('.tags');tag.remove();box.dispatchEvent(new Event('input',{bubbles:true}));return}
  const sg=t.closest('[data-seg-to]');if(sg){showSeg(sg.dataset.segTo);return}
  const qc=t.closest('.qc');if(qc){const f=F[kind],q=qc.dataset.q;f.qual=f.qual.includes(q)?f.qual.filter(x=>x!==q):[...f.qual,q];vList();return}
  if(t.closest('[data-close]')){closeSheet();return}
  const pr=t.closest('[data-prop]');if(pr){markProposed(pr.dataset.pk,pr.dataset.prop,pr.dataset.pb||cur.id);return}
  const pk=t.closest('[data-k][data-id]');if(pk){openP(pk.dataset.k,pk.dataset.id,pk.dataset.seg);return}
  const bk=t.closest('[data-b]');if(bk){openBien(bk.dataset.b);return}
  const id=(t.closest('button,a')||{}).id;
  const acts={
    addP:()=>openP(kind,null),addB:()=>openBien(null),saveP,saveB,delP:delCur,delB:delCur,rmEx:removeExamples,saveS:saveSettings,
    anonP:()=>{if(cur)anonymize(cur.k,cur.id)},
    expP:()=>{const p=getP(cur.k,cur.id);if(p)saveFile('fiche-'+norm(name(p)).replace(/[^a-z0-9]+/g,'-')+'.json',JSON.stringify({type:'prospect '+cur.k,exporte:today(),fiche:strip(p)},null,2),cur.k,cur.id)},
    fbtn:()=>{const p=$('#fpanel'),open=p.hidden;p.hidden=!open;$('#fbtn').setAttribute('aria-expanded',String(open));if(open)vListPanel()},
    fadd:()=>{F[kind].extra.push({k:'',op:'contient',v:''});vListPanel()},
    fclear:()=>clearF(),fclear2:()=>clearF(),
    copyCalls:()=>{const b=curBien();if(!b)return;const r=matchBien(b),ok=r.list.filter(x=>okAny(x.p));copy(ok.map(x=>[name(x.p),(x.p.okTel||x.p.okSms)?(x.p.tel||''):(x.p.email||''),okChan(x.p).join('/'),x.p.qualif||'',x.m.pct+' %',LVL[x.m.lvl]].join(' — ')).join('\n'),'Liste d’appels copiée')},
    copyMention:()=>copy(mentionText(),'Mention copiée')};
  if(id&&acts[id]){acts[id]();return}
  if(t.closest('[data-new]')){openP(kind,null);return}
  if(t.closest('[data-newb]')){openBien(null);return}
  const xd=t.closest('[data-xdel]');if(xd){F[kind].extra.splice(+xd.dataset.xdel,1);vListPanel();vListBody();return}
  const an=t.closest('[data-anon]');if(an){const [k,i]=an.dataset.anon.split('/');anonymize(k,i);return}
  const pu=t.closest('[data-purge]');if(pu){const [k,i]=pu.dataset.purge.split('/');purge(k,i,pu);return}
  const ex=t.closest('[data-exp]');if(ex){exportAll(ex.dataset.exp);return}
});
function clearF(){const s=F[kind].sort;F[kind]=Object.assign(newF(),{sort:s});vList();if(!$('#fpanel').hidden)vListPanel()}
async function copy(text,msg){try{await navigator.clipboard.writeText(text);toast(msg)}catch(e){toast('Copie impossible dans cette vue')}}
document.addEventListener('keydown',e=>{
  if(e.key==='Escape'&&!$('#sheet').hidden){closeSheet();return}
  const t=e.target;
  if(t.matches('.tags input')&&(e.key==='Enter'||e.key===',')){e.preventDefault();addTag(t);return}
  if(t.matches('.tags input')&&e.key==='Backspace'&&!t.value){const last=$$('.tag',t.closest('.tags')).pop();if(last){last.remove();t.closest('.tags').dispatchEvent(new Event('input',{bubbles:true}))}return}
  if((e.key==='Enter'||e.key===' ')&&t.matches('tr[data-id],.row,.bc')){e.preventDefault();t.click()}
});
document.addEventListener('focusout',e=>{if(e.target.matches('.tags input')&&e.target.value.trim())addTag(e.target)});
document.addEventListener('input',e=>{
  const t=e.target;
  if(t.matches('.tags input')&&(e.inputType==='insertReplacementText'||e.inputType===undefined)&&t.value&&$$('option',$('#'+t.getAttribute('list'))).some(o=>o.value===t.value)){addTag(t);return}
  if(t.id==='q'){F[kind].q=t.value;vListBody();return}
  if(t.id==='qb'){FB.q=t.value;vBiens();return}
  if(t.dataset.ff){const f=F[kind];f[t.dataset.ff]=t.type==='checkbox'?t.checked:t.value;vListBody();return}
  if(t.dataset.x!==undefined&&t.dataset.xp==='v'){F[kind].extra[+t.dataset.x].v=t.value;vListBody();return}
  if(t.closest('#pform')&&(t.name==='tel'||t.name==='email')){cur.dupOk=false;checkDup()}
  if(t.closest('#bform')){clearTimeout(liveT);liveT=setTimeout(liveMatch,180)}
});
document.addEventListener('change',e=>{
  const t=e.target;
  if(t.id==='sort'){F[kind].sort=t.value;vListBody();return}
  if(t.id==='fop'){FB.op=t.value;vBiens();return}
  if(t.id==='fsb'){FB.st=t.value;vBiens();return}
  if(t.dataset.ff&&t.tagName==='SELECT'){F[kind][t.dataset.ff]=t.value;vListBody();return}
  if(t.dataset.x!==undefined&&t.dataset.xp!=='v'){const c=F[kind].extra[+t.dataset.x];c[t.dataset.xp]=t.value;if(t.dataset.xp==='k'){c.op=['number','date'].includes((fieldsOf(SPEC[kind]).find(x=>x[0]===t.value)||[])[2])?'ge':'contient';c.v=''}vListPanel();vListBody();return}
  const pf=t.closest('#pform');
  if(pf&&['okTel','okSms','okMail'].includes(t.name)&&t.checked){const d=$('[name=consentDate]',pf);if(d&&!d.value)d.value=today()}
  if(pf&&t.name==='stop'&&t.checked)for(const n of ['okTel','okSms','okMail']){const c=$(`[name=${n}]`,pf);if(c)c.checked=false}
  if(pf&&['okTel','okSms','okMail'].includes(t.name)&&t.checked){const s=$('[name=stop]',pf);if(s)s.checked=false}
  const bf=t.closest('#bform');
  if(bf&&t.name==='op'){const v=curBien();v.op=t.value;if(!(v.op==='Vente'?O.typesV:O.typesL).includes(v.type))v.type=null;bf.innerHTML=formHTML(bienSpec(v.op),v);liveMatch();return}
  if(bf){clearTimeout(liveT);liveT=setTimeout(liveMatch,120)}
});
document.addEventListener('submit',e=>{e.preventDefault();if(e.target.id==='hadd')addHist(e.target);else if(e.target.id==='pform')saveP();else if(e.target.id==='bform')saveB()});
addEventListener('hashchange',()=>{if(ME)route()});

/* ---------- démarrage ---------- */
async function sync(force){
  if(!ME)return;
  try{
    const r=await api('data',null,force||!REV?'':'&rev='+REV);
    if(!r.unchanged){
      REV=r.rev;for(const c of ['location','vente','biens'])D[c]=r[c]||[];D.biens=[...D.biens,...(r.biens_ext||[])];EXT_ERR=r.biens_ext_erreur||'';for(const c of KINDS)D[c].forEach(normP);
      S=Object.assign({},DEF_S,r.settings||{});if(!inList('Nogent-sur-Seine',S.secteurs))S.secteurs=[...arr(S.secteurs),...NOGENT];USERS=r.users||{};
      for(const k in ready)ready[k]=true;
      note([r.unreadable?r.unreadable+' fiche(s) illisible(s) : la clé de chiffrement a-t-elle changé ?':'',EXT_ERR].filter(Boolean).join(' · '));
      refresh();
    }
  }catch(e){if(e.code===401)showLogin();else note(e.message||'Connexion au serveur impossible.')}
}
function showLogin(msg){
  ME=null;clearInterval(pollT);closeSheet();
  location.href='/pages/login.php';
}
function startApp(u){
  ME=u;me=u.id;admin=u.role==='editeur';ro=u.role==='lecteur';
    sync(true);clearInterval(pollT);pollT=setInterval(()=>{if(!document.hidden&&!busy)sync()},30000);
  route();
}
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&ME)sync()});
function doLogout(){location.href='/pages/logout.php'}
function acctForm(){
  const el=$('#acct');if(!el||!ME)return;
  el.innerHTML=`<p class="mute">Connexion, mot de passe et double authentification : ceux de ton compte AD'Hub.</p>`;
}
async function loadUsers(){
  const el=$('#users');if(!el)return;
  try{
    const r=await api('users');
    el.innerHTML=`<p class="mute">Les comptes qui voient l’onglet Prospects sont réglés dans AD'Hub (fichier inc/prospects.php). Pour ajouter quelqu’un, demande-le à l’administrateur.</p><div class="plist">${r.users.map(u=>`<div class="prow"><div class="grow"><b>${esc(u.name)}</b> <span class="tg">${esc(u.role)}</span>${u.active?'':'<span class="tg stop">sans compte AD\'Hub actif</span>'}<small>${esc(u.email)}</small></div></div>`).join('')}</div>`;
  }catch(e){el.innerHTML=`<p class="err">${esc(e.message||'Chargement impossible.')}</p>`}
}
async function loadAudit(){
  const el=$('#audit');if(!el)return;
  try{const r=await api('audit_log');el.innerHTML=`<div class="scroll"><table class="pt"><thead><tr><th>Date (UTC)</th><th>Qui</th><th>Action</th><th>Détail</th></tr></thead><tbody>${r.log.map(x=>`<tr style="cursor:default"><td style="white-space:nowrap">${esc(x.at)}</td><td>${esc(x.name||'—')}</td><td>${esc(x.action)}</td><td>${esc([x.col,x.fiche_id,x.detail].filter(Boolean).join(' · '))}</td></tr>`).join('')}</tbody></table></div>`}
  catch(e){el.innerHTML=`<p class="err">${esc(e.message)}</p>`}
}
document.addEventListener('submit',async e=>{
  const f=e.target,fid=f.getAttribute('id');
},true);
document.addEventListener('click',e=>{
  const t=e.target;
  if(t.closest('#logout')){doLogout();return}
  if(t.closest('#loadAudit')){loadAudit();return}
});
async function boot(){
  try{const r=await api('me');CSRF=r.csrf;if(r.user)startApp(r.user);else showLogin()}
  catch(e){if(e.code===401)showLogin();else note(e.message||'Serveur injoignable.')}
}
boot();
}
