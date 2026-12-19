import { cp, mkdir, rm } from 'node:fs/promises';
await rm('dist', {recursive:true,force:true});
await mkdir('dist',{recursive:true});
for (const file of ['index.html','sw.js','data','img']) await cp(file,`dist/${file}`,{recursive:true});
