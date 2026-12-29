# shopware-impact Specification

## Purpose
What `symbol` and `diff` show in a Shopware project, where the facts come from, and what the tool says when it does not know something.

## Requirements

### Requirement: Supported versions
`symbol` and `diff` SHALL work in Shopware 6.4.8 to 6.7.

#### Scenario: Services described in XML or in PHP
- **WHEN** the same decorator is described in XML in one project and in PHP in another
- **THEN** both graphs show it

### Requirement: Callers
The tool SHALL show the callers of a changed method in the core, in packages and in plugins, also in plugins that are not active.

#### Scenario: Call through an abstract class, known from the container
- **WHEN** a class calls the method on an abstract type and the container passes the changed class to its constructor
- **THEN** the caller is shown as certain

#### Scenario: Call through an abstract class, not known
- **WHEN** the container does not tell which class is passed
- **THEN** the caller is shown as possible

### Requirement: Decorators
The tool SHALL show which decorators wrap a changed method, and what a changed decorator wraps.

#### Scenario: Decorated service is changed
- **WHEN** a method changes and a decorator of its service has the same method
- **THEN** the decorator is shown as wrapping it

#### Scenario: Decorator is changed
- **WHEN** a method of a decorator changes
- **THEN** the decorated method and its callers are shown

#### Scenario: Several decorators
- **WHEN** a service has several decorators
- **THEN** they are shown in the order in which they run

#### Scenario: Own name for the wrapped service in Shopware 6.4
- **WHEN** the container has no tag for a decorator, and the decorator gives the wrapped service another name than `<decorator>.inner`
- **THEN** the decorator is not shown

### Requirement: Events
The tool SHALL connect dispatched events with their listeners in both directions.

#### Scenario: Changed method dispatches an event
- **WHEN** a changed method dispatches an event object
- **THEN** the event and its listeners are shown with their priorities

#### Scenario: Changed listener
- **WHEN** a method changes that the container registers as a listener
- **THEN** its event and the methods that dispatch it are shown

#### Scenario: Event with a text name
- **WHEN** no code dispatches the name directly, such as `product.written`
- **THEN** the event is shown and the report says that its dispatchers are not known

### Requirement: Ways into the code
"What to check" SHALL list the routes, message handlers, scheduled tasks and console commands that reach the change.

#### Scenario: Route as an attribute or in a comment
- **WHEN** an affected method has `#[Route]` or `@Route`
- **THEN** the path of the route is listed, with the prefix of its class

#### Scenario: Route with a path that cannot be read
- **WHEN** the path of a route is not a text or a constant that the tool can read, such as the value of an enum
- **THEN** the route is not listed

#### Scenario: Message handler
- **WHEN** an affected method handles a message
- **THEN** the message is listed

### Requirement: Tests
"What to check" SHALL list the PHPUnit tests that reach the change.

#### Scenario: Plugin with its own configuration
- **WHEN** a test is below a `phpunit.xml` or `phpunit.xml.dist`
- **THEN** the command uses the nearest one

#### Scenario: No configuration
- **WHEN** there is none
- **THEN** the test is listed without a command

### Requirement: The container can be missing, old or incomplete
The tool SHALL say what it does not know and SHALL still show the callers.

#### Scenario: No container
- **WHEN** no debug container is found
- **THEN** the report says that decorators and listeners are missing and names the command that creates the container

#### Scenario: Old container
- **WHEN** `composer.lock`, a service file, or a PHP file with `getSubscribedEvents()` or a service attribute such as `#[AsEventListener]` is newer than the container
- **THEN** the report warns that decorators and listeners can be outdated

#### Scenario: Plugin that is not active
- **WHEN** the changed code is in a plugin without any service in the container
- **THEN** the report says that the plugin is not active

#### Scenario: Several containers
- **WHEN** `var/cache` has more than one
- **THEN** the newest is used and the report names it

### Requirement: Files that are not followed
`diff` SHALL list changed files that it does not follow, with the reason.

#### Scenario: Service configuration
- **WHEN** a file in `DependencyInjection` or `Resources/config` changes
- **THEN** it is listed as service configuration that is not followed

#### Scenario: Template
- **WHEN** a Twig template changes
- **THEN** it is listed as not analysed

### Requirement: The shop is only read
The tool SHALL NOT run code of the shop, and SHALL write only the index in `var/impact-graph` and the report that the user asks for with `--output`.

#### Scenario: Analysis
- **WHEN** any command runs
- **THEN** no file of the shop is included, and no other file is created
