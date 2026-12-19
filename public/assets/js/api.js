async function api(path, method = 'GET', data) {
    const headers = {'X-TUG-Request':'1'};
    if (data && !(data instanceof FormData)) { headers['Content-Type']='application/json'; data=JSON.stringify(data); }
    const response=await fetch('/api/'+path,{method,headers,body:data});
    const result=await response.json();
    if (!response.ok) throw new Error(result.error || 'Ошибка запроса');
    return result;
}
