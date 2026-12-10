import { useEffect, useMemo, useState } from 'react';
import { Activity, Bell, ChevronDown, Clock3, Search, ShieldAlert, ShieldCheck, Wallet, Zap, ArrowUpRight } from 'lucide-react';

type Decision = { session_id:string; seq:number; type:string; decision:string; reason_codes:string[]; matched_rules:string[]; balance_after:number|null; event_ts:string; payload:any };
type Hold = { id:number; session_id:string; event_seq:number; account_id:string; counterparty_account_id:string|null; event_type:string; amount:number; status:string; verdict:string|null; last_seq:number; created_at:string };
type Account = { session_id:string; account_id:string; balance:number; frozen:boolean; held:number };
type Session = { session_id:string; last_seq:number; rules_version:string|null; account_count:number; hold_count:number; updated_at:string };
type Dashboard = { health:string; counts:Record<string,number>; decisions:Decision[]; holds:Hold[]; accounts:Account[]; sessions:Session[] };

const API=import.meta.env.VITE_API_URL||'http://localhost:8000/api';
const tabs=['Overview','Transactions','Fraud alerts','Accounts','Rulesets','Holds','Sessions'];

export default function App(){
  const [tab,setTab]=useState('Overview');
  const [health,setHealth]=useState('checking');
  const [data,setData]=useState<Dashboard|null>(null);
  const [error,setError]=useState('');
  const [query,setQuery]=useState('');

  useEffect(()=>{
    fetch(`${API}/health`).then(r=>r.json()).then(d=>setHealth(d.status)).catch(()=>setHealth('offline'));
  },[]);
  useEffect(()=>{
    fetch(`${API}/dashboard`).then(async r=>{if(!r.ok) throw new Error(`Dashboard unavailable (${r.status})`);return r.json();}).then(setData).catch(e=>setError(e.message));
  },[]);

  const decisions=useMemo(()=>{
    const needle=query.toLowerCase();
    return (data?.decisions||[]).filter(d=>`${d.session_id} ${d.type} ${d.decision} ${d.reason_codes.join(' ')}`.toLowerCase().includes(needle));
  },[data,query]);

  const navIcons=[<Activity/>,<Wallet/>,<ShieldAlert/>,<Wallet/>,<Zap/>,<Clock3/>,<Activity/>];
  const count=(d:string)=>data?.counts[d]||0;
  return <div className="shell">
    <aside className="sidebar">
      <div className="brand"><div className="brandmark"><ShieldCheck size={21}/></div><div><b>NIGHT WATCH</b><small>RISK INTELLIGENCE</small></div></div>
      <div className="workspace"><span className="dot"/> BYTE CITY BANK <ChevronDown size={14}/></div>
      <div className="navlabel">WORKSPACE</div>
      {tabs.map((name,i)=><button key={name} className={`navitem ${tab===name?'active':''}`} onClick={()=>setTab(name)}>{navIcons[i]}{name}{name==='Fraud alerts'&&<span className="count">{(data?.decisions||[]).filter(d=>d.decision==='DECLINE'||d.decision==='HOLD').length}</span>}</button>)}
      <div className="sidebottom"><div className="livebox"><span className="pulse"/> LIVE MONITORING <b>{health==='ok'?'ON':'OFF'}</b><small>{health==='ok'?'All systems operational':'API unavailable'}</small></div><div className="profile"><div className="avatar">RA</div><div><b>Risk Analyst</b><small>Operations desk</small></div></div></div>
    </aside>
    <main className="main">
      <header><div><span className="eyebrow">RISK OPERATIONS / {tab.toUpperCase()}</span><h1>{tab==='Overview'?'Good evening, Analyst':tab}</h1><p>Monitor transaction activity and protect Byte City Bank in real time.</p></div><div className="headright"><div className={`api-status ${health==='ok'?'':'bad'}`}><span/> API {health==='ok'?'CONNECTED':health.toUpperCase()}</div><button className="iconbtn" aria-label="Search"><Search/></button><button className="iconbtn" aria-label="Notifications"><Bell/></button></div></header>
      {error&&<div className="errorstate">{error}</div>}
      {!data&&!error&&<div className="loadingstate">Loading live dashboard...</div>}
      {data&&<>
        {tab==='Overview'&&<>
          <section className="hero"><div><div className="hero-tag"><span className="pulse"/> LIVE THREAT OVERVIEW</div><h2>Every transaction.<br/><em>One line of defense.</em></h2><p>Night Watch is evaluating banking events against the active fraud ruleset.</p><button className="primary" onClick={()=>setTab('Transactions')}>Explore transactions <ArrowUpRight size={16}/></button></div></section>
          <section className="metrics">
            <Metric label="Transactions screened" value={String(count('APPROVE')+count('HOLD')+count('DECLINE'))} note="live processed events"/>
            <Metric label="Approved" value={String(count('APPROVE'))} note="approved decisions"/>
            <Metric label="Held" value={String(count('HOLD'))} note="awaiting analyst"/>
            <Metric label="Declined" value={String(count('DECLINE'))} note="blocked decisions"/>
          </section>
          <DecisionTable decisions={decisions.slice(0,8)} onView={()=>setTab('Transactions')}/>
        </>}
        {tab==='Transactions'&&<><Toolbar query={query} setQuery={setQuery}/><DecisionTable decisions={decisions}/></>}
        {tab==='Fraud alerts'&&<><Toolbar query={query} setQuery={setQuery}/><DecisionTable decisions={decisions.filter(d=>d.decision==='DECLINE'||d.decision==='HOLD'||d.matched_rules.length>0)}/></>}
        {tab==='Accounts'&&<AccountTable accounts={data.accounts}/>}
        {tab==='Holds'&&<HoldTable holds={data.holds}/>}
        {tab==='Sessions'&&<SessionTable sessions={data.sessions}/>}
        {tab==='Rulesets'&&<RulesTable sessions={data.sessions}/>}
      </>}
    </main>
  </div>
}

function Metric({label,value,note}:any){return <div className="metric"><small>{label}</small><strong>{value}</strong><span className="metric-note">{note}</span></div>}
function Toolbar({query,setQuery}:{query:string,setQuery:(v:string)=>void}){return <div className="toolbar"><input value={query} onChange={e=>setQuery(e.target.value)} placeholder="Search session, type, decision, or reason" aria-label="Search decisions"/></div>}
function DecisionTable({decisions,onView}:{decisions:Decision[];onView?:()=>void}){return <section className="panel recent"><div className="panelhead"><div><h3>Recent risk events</h3><p>Latest decisions stored by the fraud engine</p></div>{onView&&<button className="textbutton" onClick={onView}>View all events <ArrowUpRight size={14}/></button>}</div><div className="tablewrap"><table><thead><tr><th>SESSION / SEQ</th><th>EVENT</th><th>DECISION</th><th>RULES</th><th>REASONS</th><th>TIME</th></tr></thead><tbody>{decisions.map(d=><tr key={`${d.session_id}-${d.seq}`}><td className="mono">{d.session_id} / {d.seq}</td><td>{d.type}</td><td><span className={`pill ${d.decision==='DECLINE'?'redpill':d.decision==='HOLD'?'amberpill':'greenpill'}`}>{d.decision}</span></td><td>{d.matched_rules.join(', ')||'—'}</td><td>{d.reason_codes.join(', ')||'NONE'}</td><td className="muted">{d.event_ts}</td></tr>)}</tbody></table>{decisions.length===0&&<div className="emptystate">No matching events</div>}</div></section>}
function AccountTable({accounts}:{accounts:Account[]}){return <section className="panel recent"><div className="panelhead"><div><h3>Accounts</h3><p>Live session account state</p></div></div><div className="tablewrap"><table><thead><tr><th>SESSION</th><th>ACCOUNT</th><th>BALANCE</th><th>HELD</th><th>STATUS</th></tr></thead><tbody>{accounts.map(a=><tr key={`${a.session_id}-${a.account_id}`}><td>{a.session_id}</td><td className="mono">{a.account_id}</td><td>৳ {a.balance.toLocaleString()}</td><td>৳ {a.held.toLocaleString()}</td><td><span className={`pill ${a.frozen?'redpill':'greenpill'}`}>{a.frozen?'FROZEN':'ACTIVE'}</span></td></tr>)}</tbody></table>{accounts.length===0&&<div className="emptystate">No accounts initialized</div>}</div></section>}
function HoldTable({holds}:{holds:Hold[]}){
  const [message,setMessage]=useState('');
  async function submitVerdict(hold:Hold,verdict:'FRAUD'|'LEGIT'){
    setMessage('');
    try{
      const event={session_id:hold.session_id,seq:hold.last_seq+1,received_at:new Date().toISOString(),ts:new Date().toISOString(),type:'ANALYST_VERDICT',ref_seq:hold.event_seq,verdict};
      const response=await fetch(`${API}/decide`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(event)});
      const body=await response.json();
      if(!response.ok) throw new Error(body.error||`Verdict failed (${response.status})`);
      setMessage(`Verdict ${verdict} submitted for ${hold.session_id}/${hold.event_seq}`);
    }catch(error){setMessage(error instanceof Error?error.message:'Verdict submission failed')}
  }
  return <section className="panel recent"><div className="panelhead"><div><h3>Holds</h3><p>Reserved transactions and analyst verdict state</p></div></div>{message&&<div className="errorstate">{message}</div>}<div className="tablewrap"><table><thead><tr><th>SESSION / REF</th><th>ACCOUNT</th><th>PAYEE</th><th>AMOUNT</th><th>STATUS</th><th>VERDICT</th><th>ACTION</th></tr></thead><tbody>{holds.map(h=><tr key={h.id}><td className="mono">{h.session_id} / {h.event_seq}</td><td>{h.account_id}</td><td>{h.counterparty_account_id||'—'}</td><td>৳ {h.amount.toLocaleString()}</td><td><span className={`pill ${h.status==='OPEN'?'amberpill':'greenpill'}`}>{h.status}</span></td><td>{h.verdict||'PENDING'}</td><td>{h.status==='OPEN'?<div className="actionrow"><button className="actionbutton fraud" onClick={()=>submitVerdict(h,'FRAUD')}>FRAUD</button><button className="actionbutton legit" onClick={()=>submitVerdict(h,'LEGIT')}>LEGIT</button></div>:'RESOLVED'}</td></tr>)}</tbody></table>{holds.length===0&&<div className="emptystate">No holds created</div>}</div></section>
}
function SessionTable({sessions}:{sessions:Session[]}){return <section className="panel recent"><div className="panelhead"><div><h3>Sessions</h3><p>Event sequence and ruleset state</p></div></div><div className="tablewrap"><table><thead><tr><th>SESSION</th><th>LAST SEQUENCE</th><th>RULESET</th><th>ACCOUNTS</th><th>OPEN HOLDS</th><th>UPDATED</th></tr></thead><tbody>{sessions.map(s=><tr key={s.session_id}><td className="mono">{s.session_id}</td><td>{s.last_seq}</td><td>{s.rules_version||'—'}</td><td>{s.account_count}</td><td>{s.hold_count}</td><td className="muted">{s.updated_at}</td></tr>)}</tbody></table>{sessions.length===0&&<div className="emptystate">No sessions initialized</div>}</div></section>}
function RulesTable({sessions}:{sessions:Session[]}){
  const [sessionId,setSessionId]=useState(sessions[0]?.session_id||'');
  const [rulesJson,setRulesJson]=useState('{"version":"R-UPDATE","default":{"decision":"APPROVE","reason":"NONE"},"rules":[]}');
  const [message,setMessage]=useState('');
  async function updateRules(){
    setMessage('');
    const session=sessions.find(s=>s.session_id===sessionId);
    if(!session){setMessage('Select an initialized session');return;}
    try{
      const rules=JSON.parse(rulesJson);
      const event={session_id:sessionId,seq:session.last_seq+1,received_at:new Date().toISOString(),ts:new Date().toISOString(),type:'RULES_UPDATE',rules};
      const response=await fetch(`${API}/decide`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(event)});
      const body=await response.json();
      if(!response.ok) throw new Error(body.error||`Ruleset update failed (${response.status})`);
      setMessage(body.error?body.error:'Ruleset update submitted');
    }catch(error){setMessage(error instanceof Error?error.message:'Invalid ruleset JSON')}
  }
  return <><section className="panel recent"><div className="panelhead"><div><h3>Rulesets</h3><p>Active ruleset version by session</p></div></div><div className="tablewrap"><table><thead><tr><th>SESSION</th><th>ACTIVE RULESET</th><th>STATUS</th></tr></thead><tbody>{sessions.map(s=><tr key={s.session_id}><td className="mono">{s.session_id}</td><td>{s.rules_version||'—'}</td><td><span className="pill greenpill">{s.rules_version?'LOADED':'NOT COMPILED'}</span></td></tr>)}</tbody></table>{sessions.length===0&&<div className="emptystate">No rulesets loaded</div>}</div></section><section className="panel rulesform"><h3>Update Ruleset</h3><label>Session<select value={sessionId} onChange={e=>setSessionId(e.target.value)}>{sessions.map(s=><option key={s.session_id} value={s.session_id}>{s.session_id}</option>)}</select></label><label>Rules JSON<textarea value={rulesJson} onChange={e=>setRulesJson(e.target.value)} /></label><button className="primary" onClick={updateRules}>Submit update</button>{message&&<div className="errorstate">{message}</div>}</section></>
}
