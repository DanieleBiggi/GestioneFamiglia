// Settimana ISO condivisa tra Menù cene e Verifica menù.
// Le date sono stringhe civili YYYY-MM-DD; gli incrementi usano UTC per evitare
// slittamenti di giorno dovuti al fuso orario o al cambio dell'ora legale.
window.GestioneMenuWeek = (() => {
  const key = 'gestioneFamiglia.menuWeekStart';
  const format = d => d.toISOString().slice(0, 10);
  const parse = value => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value || '')) return null;
    const d = new Date(value + 'T00:00:00Z');
    return !Number.isNaN(d.getTime()) && format(d) === value ? d : null;
  };
  const monday = date => {
    const d = new Date(date);
    d.setUTCDate(d.getUTCDate() - ((d.getUTCDay() + 6) % 7));
    return d;
  };
  const dateToWeek = value => {
    const d = parse(value);
    if (!d) return null;
    d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7));
    const year = String(d.getUTCFullYear()).padStart(4, '0');
    const first = parse(year + '-01-01');
    const week = Math.ceil(((d - first) / 86400000 + 1) / 7);
    return year + '-W' + String(week).padStart(2, '0');
  };
  const weekToDate = value => {
    const match = /^(\d{4})-W(\d{2})$/.exec(value || '');
    if (!match || Number(match[2]) < 1 || Number(match[2]) > 53) return null;
    // ISO 8601: la settimana 1 è quella che contiene il 4 gennaio.
    const d = monday(parse(match[1] + '-01-04'));
    d.setUTCDate(d.getUTCDate() + (Number(match[2]) - 1) * 7);
    const result = format(d);
    return dateToWeek(result) === value ? result : null;
  };
  const shift = (value, step) => {
    const d = parse(value);
    if (!d || !Number.isInteger(step)) return null;
    d.setUTCDate(d.getUTCDate() + step * 7);
    return format(d);
  };
  const defaultStart = () => {
    const today = new Date();
    const localDate = [String(today.getFullYear()).padStart(4, '0'), String(today.getMonth()+1).padStart(2,'0'), String(today.getDate()).padStart(2,'0')].join('-');
    const start = monday(parse(localDate));
    return today.getDay() === 6 || today.getDay() === 0 ? shift(format(start), 1) : format(start);
  };
  const get = () => {
    try {
      const saved = parse(localStorage.getItem(key));
      if (saved) return format(monday(saved));
    } catch (_) {}
    return defaultStart();
  };
  const set = value => {
    const parsed = parse(value);
    if (!parsed) return;
    try { localStorage.setItem(key, format(monday(parsed))); } catch (_) {}
  };
  return { get, set, dateToWeek, weekToDate, shift };
})();
