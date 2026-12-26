# Changelog

## 0.1.0 (not released yet)

- First version: `Delta`, `AttributeMap`, `Op` and `OpIterator` of quill-delta 5.1.0, with its fast-diff
  1.3.0 text diff, embed handlers and UTF-16 lengths. Results match quill-delta's byte for byte
  (about 180,000 random calls checked before the first release).
- PHP extras: `Delta::fromJson` / `toJson` (keep `{}`, JavaScript number formatting and lone surrogates),
  `toArray`, `equals`, `JsonSerializable`, `IteratorAggregate` and `Countable` on `Delta`,
  `FastDiff::diff` and `Json::encode` / `decode`.
