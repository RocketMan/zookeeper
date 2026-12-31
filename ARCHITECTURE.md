# Zookeeper Engine Architecture

## Overview

The Zookeeper Engine provides the application framework responsible
for processing HTTP requests and coordinating the various components
of the Zookeeper application.

Request processing is organised into a hierarchy of distinct responsibilities:
* **Router** -- identifies the appropriate dispatcher for an incoming request.
* **Dispatcher** -- processes the request, either directly or by delegating
  to a Controller or RequestHandler.
* **Controller** -- implements application-level request handling.
* **MenuItem** -- implements an individual UI action or subaction.

Not every request passes through every layer.  Some dispatchers handle
requests directly, while application requests are delegated through
Controllers and, in the case of UI requests, ultimately to MenuItems.


## Request processing

An incoming HTTP request is provided to the Zookeeper application as a
PSR-7 `ServerRequestInterface`. Zookeeper creates its own immutable
`Request` representation and manages it within the `RequestContext`
for the duration of request processing.

The Router examines the request URI and selects a matching route. It
returns an updated `Request`, containing any attributes associated
with the matched route, together with the dispatcher designated to
handle it.  Each `Request` instance is immutable.

The routed request is then made available through the
`RequestContext`, and the selected dispatcher is invoked.

Dispatchers either process the request directly or delegate to the
appropriate application-level component. During processing, components
contribute to the current HTTP response through the response
infrastructure.

## Router

The Router is responsible for matching incoming request URIs against
the application's configured route definitions.

Each route associates a URI pattern with a dispatcher and may also
define additional request attributes.

When a route matches, the Router:
* Identifies the matching route based on the request URI;
* Extracts any parameters captured by the URI pattern;
* Adds the captured parameters and configured route attributes
  to the application Request;
* Returns the enriched request together with the selected dispatcher.

The Router does not process the request itself. Its responsibility
ends with selecting the appropriate dispatcher and preparing the
request for dispatch.

## Dispatchers

Dispatchers form the first layer of request handling. Each dispatcher
is responsible for a particular category of request and either handles
it directly or delegates further processing.

Zookeeper currently has four dispatchers:

### AppDispatcher

`AppDispatcher` handles application-level requests. It selects the
appropriate Controller based on the `target` parameter.

The target may be supplied directly by the request or provided as
metadata by the Router during route matching. This allows the routing
configuration to determine the application target without necessarily
requiring it to be specified in the request itself.

Once selected, the Controller is invoked to perform the
application-specific processing.

### ApiDispatcher

`ApiDispatcher` handles API requests by delegating to RequestHandlers.

The application provides the RequestHandler implementation, while the
underlying API dispatch infrastructure is provided by EOS New Media
JSON:API.

This separates the application's API operations from the
infrastructure responsible for interpreting and dispatching JSON:API
requests.

### AssetMinifier and MarkdownHandler

`AssetMinifier` handles requests for application assets that require
minification. It resolves and processes the requested resource, taking
account of caching and conditional HTTP requests, and produces the
corresponding response.

`MarkdownHandler` handles requests for Markdown resources. It resolves
the requested resource, converts its content into the appropriate
output, and produces the corresponding response, including the
relevant content and caching headers.

ApiDispatcher, AssetMinifier and MarkdownHandler all handle their
respective requests without delegating to application Controllers.

## Controllers

Controllers implement application-level request handling and are
invoked by `AppDispatcher`.

Zookeeper has approximately a dozen Controllers, each responsible for
a particular area or category of application functionality.

Controllers provide the application-specific processing that sits
above the lower-level HTTP and dispatch infrastructure. They may
handle a request directly or delegate to more specialised components.

### UIController

`UIController` is responsible for all user-interface requests. Rather
than implementing individual UI operations itself, it delegates to the
appropriate MenuItem.

It selects a MenuItem based on the `action` and `subaction` parameters
supplied by the request:
* If no `action` is specified, a default MenuItem is selected;
* If an `action` is specified but no `subaction` is given
  the default MenuItem for that action is selected;
* Otherwise, the MenuItem corresponding to the specified
  `action` and `subaction` is selected.

This separates the general UI request-handling responsibilities from
the implementation of individual actions.

## MenuItems

MenuItems implement individual UI actions and subactions.

Each MenuItem is responsible for a specific operation within the user
interface. `UIController` determines which MenuItem corresponds to the
requested action and delegates processing accordingly.

This arrangement allows the UI to be organised into discrete
functional units, without requiring `UIController` to contain the
implementation of every available operation.

## Request context

The Engine provides contextual access to the current request and
response through the `RequestContext` service.

This context maintain stacks of their respective request and response,
allowing nested request processing without requiring request and
response instances to be passed explicitly through the application.

When Zookeeper begins processing a request, it creates an immutable
application `Request` from the incoming PSR-7
`ServerRequestInterface`, applies the attributes generated by routing,
and pushes the resulting instance onto the `RequestContext` context
stack.

Components can obtain the current request by accessing
`RequestContext`, without needing to receive it as a method parameter
or constructor dependency.

Each request-processing invocation creates a new response and pushes
it onto the `RequestContext` stack. Components can then contribute
response content, status, headers and cookies through the current
`Response` instance.

This allows different layers to contribute to the response
independently, without having to pass a response object through the
dispatch hierarchy.

### Nested request processing

A component processing a request can invoke Zookeeper's
`processRequest()` method with another PSR-7
`ServerRequestInterface`. Zookeeper creates and routes a new
application request, and establishes new request and response contexts
for the nested invocation.

When the subrequest completes, its response is returned to the caller,
and the previous request and response contexts are restored.

Consequently, a subrequest can be processed through the same routing
and dispatch infrastructure as an ordinary request, whilst remaining
isolated from its parent's request and response state.

Only the outermost response is sent to the HTTP client. Responses
generated by subrequests remain available to the invoking component
for further processing or incorporation into the parent response.

## Processing hierarchy

The following illustrates the principal request-processing paths and
their delegation relationships:

                    HTTP Request
                         |
                         v
                      Zookeeper
                         |
                         v
                       Router
                         |
          +--------------+--------------+
          |              |              |
          v              v              v
    AppDispatcher   ApiDispatcher  AssetMinifier
          |              |            MarkdownHandler
          |              v              |
          |       ENM JSON:API          v
          |       Infrastructure     Response
          |              |
          |              v 
          |       RequestHandler
          |              | 
          v              v
     Controller       Response
       UIController
          |
          v
       MenuItem
          |
          v
       Response

              

The API, asset and markdown paths are handled by their respective
dispatchers. The application path proceeds through `AppDispatcher` and
a Controller; UI requests handled by `UIController` proceed to a
MenuItem.

The request and response contexts operate across these paths,
providing access to the current request and response throughout
processing.

The architecture therefore separates URI-based routing, request
dispatch, application-level processing and individual UI operations,
with each layer having a distinct responsibility.

## Object lifecycle and contextualisation

Dependency injection in Zookeeper uses singleton
instances. Controllers and MenuItems, however, are generally
instantiated explicitly by their dispatching parent: `AppDispatcher`
creates Controllers, and `UIController` creates MenuItems. This gives
each request its own instances, allowing them to maintain
request-specific state without interference from nested subrequests.

Occasionally, a MenuItem needs to delegate to another MenuItem. In
this case, the delegated MenuItem is injected as a dependency, but the
injected singleton is not used directly. Instead, the calling MenuItem
obtains a new, request-specific instance by calling the injected MenuItem's
`withContextFrom($this)`.

This method both creates an independent instance from the injected
singleton and as well, populates it with the calling MenuItem's Twig
context.  Thus, delegated MenuItems retain request isolation whilst
participating in the appropriate presentation context.
