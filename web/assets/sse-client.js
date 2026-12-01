'use strict';

/** Standalone SSE decoder; safe across split UTF-8 code points and split frames. */
window.SseClient = {
  async consume(response, onEvent) {
    if (!response.body) throw new Error('浏览器或代理不支持读取流式响应。');
    const reader = response.body.getReader();
    const decoder = new TextDecoder('utf-8');
    let buffer = '';
    let eventType = 'message';
    let dataLines = [];
    let sawDone = false;

    function dispatch() {
      if (!dataLines.length) { eventType = 'message'; return; }
      const raw = dataLines.join('\n');
      const type = eventType;
      dataLines = [];
      eventType = 'message';
      let value;
      try { value = JSON.parse(raw); }
      catch (_) { throw new Error('服务器返回的流式数据无法解析。'); }
      onEvent(type, value);
      if (type === 'done') sawDone = true;
    }
    function processLine(line) {
      if (line.endsWith('\r')) line = line.slice(0, -1);
      if (!line) { dispatch(); return; }
      if (line.startsWith(':')) return;
      const idx = line.indexOf(':');
      const field = idx < 0 ? line : line.slice(0, idx);
      let value = idx < 0 ? '' : line.slice(idx + 1);
      if (value.startsWith(' ')) value = value.slice(1);
      if (field === 'data') dataLines.push(value);
      else if (field === 'event') eventType = value;
    }
    function processChunk(chunk) {
      buffer += chunk;
      if (buffer.length > 1024 * 1024) throw new Error('收到过大的流式事件。');
      let idx;
      while ((idx = buffer.indexOf('\n')) >= 0) {
        const line = buffer.slice(0, idx);
        buffer = buffer.slice(idx + 1);
        processLine(line);
      }
    }
    try {
      while (!sawDone) {
        const {done, value} = await reader.read();
        if (done) break;
        processChunk(decoder.decode(value, {stream:true}));
      }
      processChunk(decoder.decode());
      if (buffer) processLine(buffer);
      dispatch();
      if (!sawDone) throw new Error('流式连接提前断开，回答可能不完整。');
    } finally {
      reader.releaseLock();
    }
  },
};
