// Reuse independently controlled SSE fixtures as synthetic job event producers.
module.exports = function serveJobs(window) {
  const existing = window.fetch;
  const jobs = new Map();
  window.fetch = async (url, options={}) => {
    if (url === 'api/stream.php?background=1') {
      const input = JSON.parse(options.body);
      const response = await existing('api/stream.php', options);
      if (!response.ok) return response.clone();
      const job = {request_id:input.request_id, chat_id:input.chat_id, message_id:1, status:'running'};
      const events = [];
      jobs.set(job.request_id, {job, events});
      let error;
      window.SseClient.consume(response, (kind, data) => {
        if (kind === 'error') error = data.message;
        else if (kind === 'done') Object.assign(job, {status:data.status, error});
        else events.push({seq:events.length+1,kind,data});
      }).catch(e => Object.assign(job, {status:'interrupted',error:e.message}));
      return Response.json({ok:true,job}, {status:202});
    }
    if (url.startsWith('api/stream.php?')) {
      const params = new URL(url, window.location.href).searchParams;
      const result = jobs.get(params.get('request_id'));
      if (!result) return Response.json({ok:false,error:'Unknown test job'}, {status:404});
      return Response.json({ok:true,job:result.job,events:result.events.filter(event=>event.seq > Number(params.get('after'))).slice(0,100)});
    }
    return existing(url,options);
  };
};
