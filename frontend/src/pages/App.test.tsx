import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import App from './App';

const dashboard={
  health:'ok',
  counts:{APPROVE:2,HOLD:1,DECLINE:1,ACK:4},
  decisions:[{
    session_id:'TEST-1',seq:6,type:'TRANSFER',decision:'HOLD',
    reason_codes:['ACCOUNT_TAKEOVER'],matched_rules:['R-ATO-03'],
    balance_after:65000,event_ts:'2026-12-10 23:20:00',payload:{}
  }],
  holds:[{
    id:1,session_id:'TEST-1',event_seq:6,account_id:'A-113',
    counterparty_account_id:'X-771',event_type:'TRANSFER',amount:15000,
    status:'OPEN',verdict:null,last_seq:6,created_at:'2026-12-10 23:20:00'
  }],
  accounts:[{session_id:'TEST-1',account_id:'A-113',balance:65000,frozen:false,held:15000}],
  sessions:[{session_id:'TEST-1',last_seq:6,rules_version:'R-2',account_count:1,hold_count:1,updated_at:'2026-12-10 23:20:00'}]
};

beforeEach(()=>{
  vi.restoreAllMocks();
  vi.stubGlobal('fetch',vi.fn(async (input)=>{
    const url=String(input);
    if(url.endsWith('/health')) return new Response(JSON.stringify({status:'ok'}),{status:200,headers:{'Content-Type':'application/json'}});
    if(url.endsWith('/dashboard')) return new Response(JSON.stringify(dashboard),{status:200,headers:{'Content-Type':'application/json'}});
    return new Response(JSON.stringify({decision:'ACK',reason_codes:['NONE'],matched_rules:[],actions:[]}),{status:200,headers:{'Content-Type':'application/json'}});
  }));
});

describe('Night Watch dashboard',()=>{
  it('renders live overview data',async()=>{
    render(<App />);
    expect(await screen.findByText('Every transaction.')).toBeInTheDocument();
  });

  it('navigates and filters transactions',async()=>{
    const user=userEvent.setup();
    render(<App />);
    await user.click(await screen.findByRole('button',{name:'Transactions'}));
    const search=await screen.findByRole('textbox',{name:'Search decisions'});
    await user.type(search,'UNKNOWN');
    expect(screen.getByText('No matching events')).toBeInTheDocument();
  });

  it('submits a LEGIT hold verdict',async()=>{
    const user=userEvent.setup();
    render(<App />);
    await user.click(await screen.findByRole('button',{name:'Holds'}));
    await user.click(await screen.findByRole('button',{name:'LEGIT'}));
    await waitFor(()=>expect(screen.getByText(/Verdict LEGIT submitted/)).toBeInTheDocument());
  });

  it('renders loading and error states',async()=>{
    vi.stubGlobal('fetch',vi.fn(async ()=>new Response('',{status:503})));
    render(<App />);
    expect(await screen.findByText(/Dashboard unavailable/)).toBeInTheDocument();
  });
});
