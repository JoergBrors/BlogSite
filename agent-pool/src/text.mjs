export const normalizeOutputLoose = (t) => String(t ?? '').replace(/\r\n?/g, '\n').replace(/<\s*script[\s\S]*?<\/\s*script\s*>/gi, '').trim();
