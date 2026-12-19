import postgres from 'npm:postgres@3.4.7';
import webpush from 'npm:web-push@3.6.7';
import bcrypt from 'npm:bcryptjs@3.0.2';
import { handler, dispatch } from './logic.mjs';
const db=postgres(Deno.env.get('SUPABASE_DB_URL')!,{max:2,prepare:false,connect_timeout:8,idle_timeout:10});
const config=(key:string)=>Deno.env.get(key)||'';
Deno.serve(async req=>handler(req,{db,config,webpush,bcrypt,background:(task:Promise<unknown>)=>EdgeRuntime.waitUntil(task)}));
