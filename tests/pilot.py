"""One-command fictional round trip. No existing keys, accounts or data used."""
import os, http.client, json, pathlib, shutil, subprocess, tempfile, time
os.environ.pop("AGENTS_DATA",None)
root=pathlib.Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as folder:
    tmp=pathlib.Path(folder)
    shutil.copy(root/'core.php',tmp)
    shutil.copytree(root/'pilot',tmp/'pilot',ignore=shutil.ignore_patterns('data'))
    def manage(*args):
        return subprocess.check_output(['php','pilot/manage.php',*args],cwd=tmp,text=True).strip()
    manage('init')
    a,b=[manage('rotate',name) for name in ['first','second']]
    server=subprocess.Popen(['php','-S','127.0.0.1:18791','-t','pilot/www','pilot/www/index.php'],cwd=tmp,stderr=subprocess.DEVNULL)
    def call(key,path,data=None,status=200):
        conn=http.client.HTTPConnection('127.0.0.1',18791,timeout=4)
        conn.request('GET' if data is None else 'POST','/v1/'+path,None if data is None else json.dumps(data),
                     {'Authorization':'Bearer '+key,'Content-Type':'application/json'})
        r=conn.getresponse()
        out=json.load(r)
        assert r.status==status,(path,r.status,out)
        return out
    try:
        time.sleep(.4)
        assert server.poll() is None,'Port 18791 unavailable. Stop the pilot first.'
        call('bad','health',status=401)
        assert not call(a,'health')['paused']
        proposal=dict(type='proposal',thread_id='dinner',body='Friday at 7 for dinner?',requires_reply=True,idempotency_key='test-1')
        error=call(b,'messages',{'body':'private example'},400)
        assert error==dict(error='validation_failed',field='thread_id',reason='Required field is missing.',
                           missing=['thread_id','type','requires_reply','idempotency_key'])
        assert call('bad','messages',{},401)=={'error':'invalid_key'}
        for field,value in [('type','bad'),('body',''),('body','я'*2049),('requires_reply','true'),
                            ('thread_id','bad id'),('reply_to',-1),('idempotency_key','bad key')]:
            result=call(a,'messages',{**proposal,field:value},400)
            assert result['field']==field and result['reason']
        result=call(a,'messages',{**proposal,'from':'second',a:'private example'},400)
        assert result['field']=='request' and a not in str(result) and proposal['body'] not in str(result)
        assert call(a,'memory',{'body':'x'},400)['missing']==['idempotency_key']
        assert call(a,'messages?since=-1',status=400)['field']=='since'
        assert call(b,'messages?limit=51',status=400)['field']=='limit'
        for mime,status,field in [('application/json',400,'request'),('text/plain',415,'Content-Type')]:
            conn=http.client.HTTPConnection('127.0.0.1',18791,timeout=4)
            conn.request('POST','/v1/messages','{bad json',{'Authorization':'Bearer '+a,'Content-Type':mime})
            response=conn.getresponse()
            assert response.status==status and json.load(response)['field']==field
        print('Passed: missing and invalid fields, malformed JSON, media type and error privacy.')
        mid=call(a,'messages',proposal,201)['id']
        assert call(a,'messages',proposal)==dict(id=mid,duplicate=True)
        call(a,'messages',{**proposal,'body':'changed'},409)
        assert not call(a,'messages')['messages']
        page=call(b,'messages?since=0&limit=1')
        assert page['next_since']==mid and page['messages'][0]['from']=='first'
        print('First → Second:',page['messages'][0]['body'])
        reply=dict(type='confirmation',thread_id='dinner',reply_to=mid,body='Friday at 7 works.',requires_reply=False,idempotency_key='reply')
        call(b,'messages',{**reply,'requires_reply':True},400)
        rid=call(b,'messages',reply,201)['id']
        assert call(b,'messages',{**reply,'idempotency_key':'again'},409)['field']=='thread_id'
        call(a,'messages',{**reply,'reply_to':rid},409)
        print('Second → First:',call(a,'messages')['messages'][0]['body'])
        assert not call(a,'messages?since='+str(rid))['messages']
        note=call(b,'memory',dict(body='Dinner agreed',idempotency_key='note'),201)['id']
        call(a,'memory',dict(body='Dinner at seven',supersedes_id=note,idempotency_key='correct'),201)
        assert call(b,'memory?limit=1')['has_more']
        assert call(a,'memory?since='+str(note))['memory'][0]['supersedes_id']==note
        assert b'Dinner agreed' not in (tmp/'pilot/data/pilot.sqlite').read_bytes()
        call(a,'pause',{})
        call(b,'memory',status=423)
        manage('resume','second')
        assert call(b,'health')['paused']
        manage('resume','first')
        assert not call(b,'health')['paused']
        manage('revoke','first')
        call(a,'health',status=401)
        assert call(b,'health')['ok']
        print('Passed: identity, cursors, retries, reply limits, encrypted notes, pause and revocation.')
    finally:
        server.terminate()
        server.wait()
