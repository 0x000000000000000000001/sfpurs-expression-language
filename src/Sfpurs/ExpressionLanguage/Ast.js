export const rtrimDots = (s) => {
  let end = s.length;
  while (end > 0 && s.charCodeAt(end - 1) === 46) {
    end--;
  }
  return end === s.length ? s : s.slice(0, end);
};

export const arrSnoc = (s) => (a) => [...a, s];
