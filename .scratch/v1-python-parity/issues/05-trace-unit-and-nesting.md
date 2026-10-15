# Trace unit and nesting

Type: grilling
Status: open
Blocked by: 01, 02

## Question

What is one trace when nobody calls the wrapper? Decide what opens a trace automatically and what joins an already open one: failover attempts, steps of a tool loop, an agent called as another agent's tool, a queued agent continuing work from a request, and several independent agent calls in one HTTP request or job. Also decide when an automatically opened trace ends and gets flushed. The answer must match how the Python SDK behaves with no active span versus inside one.
