# Roadmap

## Where 1.0 stands

| | WHM API 1 | UAPI |
| --- | --- | --- |
| Typed method (generated) | 621 of 630 (98.6%) | 680 of 693 (98.1%) |
| Hand-written, typed results | 78 functions | through `asUser()` |
| Callable by name | every function, with `Whm::call()` or `Whm::callJson()` | every function, with `uapi()` or `uapiJson()` |

The functions without a typed method take a JSON body or a file upload; see [coverage](coverage.md).

## Next

- Typed result objects for more generated functions, starting with the ones people ask for.
