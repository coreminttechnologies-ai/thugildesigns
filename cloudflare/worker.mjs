export default {
  async scheduled(event, env, ctx) {
    if (!env.THUGIL_PROXY_SECRET) return;
    const upstream = new URL(env.SUPABASE_API_URL);
    upstream.searchParams.set('action','dispatch');
    ctx.waitUntil(fetch(upstream,{method:'POST',headers:{'x-thugil-proxy':env.THUGIL_PROXY_SECRET,'x-thugil-cron':'1','x-thugil-request':'1','content-type':'application/json'},body:'{}'}).then(r=>{if(!r.ok)throw new Error('Scheduled dispatch failed')}));
  },
  async fetch(req, env) {
    const url = new URL(req.url);
    if (url.pathname !== '/api.php') return env.ASSETS.fetch(req);
    const headers = {'content-type':'application/json; charset=utf-8','cache-control':'no-store, private','x-content-type-options':'nosniff'};
    const err=(message,status)=>new Response(JSON.stringify({error:message}),{status,headers});
    if (url.searchParams.get('action')==='dispatch') return err('Unknown request.',404);
    if (!env.THUGIL_PROXY_SECRET) return err('The store server is not configured yet.',503);
    // Do not forward arbitrary headers, credentials or redirects to another origin.
    if (req.method !== 'GET' && req.method !== 'POST') return err('Method not allowed.',405);
    if (req.method === 'POST' && (req.headers.get('x-thugil-request')!=='1' || !req.headers.get('content-type')?.startsWith('application/json') || (req.headers.get('origin') && req.headers.get('origin')!==url.origin))) return err('Invalid request.',403);
    const upstream = new URL(env.SUPABASE_API_URL);
    upstream.search = url.search;
    const h = new Headers({'x-thugil-proxy':env.THUGIL_PROXY_SECRET,'x-thugil-client-ip':req.headers.get('cf-connecting-ip')||'unknown','x-thugil-site':url.origin});
    for (const key of ['cookie','content-type','x-thugil-request']) if(req.headers.has(key))h.set(key,req.headers.get(key));
    if (env.ADMIN_INITIAL_PASSWORD && url.searchParams.get('action')==='login') h.set('x-thugil-initial-password',encodeURIComponent(env.ADMIN_INITIAL_PASSWORD));
    try {
      const r=await fetch(upstream,{method:req.method,headers:h,body:req.method==='POST'?req.body:undefined,redirect:'manual'});
      if (r.status>=300 && r.status<400) return err('Store service unavailable.',502);
      const cookie=r.headers.get('set-cookie');
      if(cookie)headers['set-cookie']=cookie;
      return new Response(r.body,{status:r.status,headers});
    } catch { return err('Store service unavailable. Please retry.',502); }
  }
};
