import re,subprocess,sys
s=open('./index.html').read()
m=re.search(r'<script>(.*?)</script>',s,re.S)
open('/tmp/_js.js','w').write(m.group(1))
r=subprocess.run(['node','/tmp/node_modules/terser/bin/terser','/tmp/_js.js','-c','-m'],capture_output=True,text=True)
if r.returncode: print(r.stderr); sys.exit(1)
out=s[:m.start()]+'<script>'+r.stdout+'</script>'+s[m.end():]
open('./dist.html','w').write(out); print(len(out))
js=m.group(1); a=js.index('//TESTHOOK-BEGIN'); z=js.index('//TESTHOOK-END')+len('//TESTHOOK-END')
open('/tmp/_jsp.js','w').write(js[:a]+js[z:])
r2=subprocess.run(['node','/tmp/node_modules/terser/bin/terser','/tmp/_jsp.js','-c','-m'],capture_output=True,text=True)
if r2.returncode: print(r2.stderr); sys.exit(1)
assert '__horda' not in r2.stdout
prod=s[:m.start()]+'<script>'+r2.stdout+'</script>'+s[m.end():]
open('./dist.prod.html','w').write(prod); print('prod',len(prod))
