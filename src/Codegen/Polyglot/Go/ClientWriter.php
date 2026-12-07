<?php

namespace Splicewire\Beam\Codegen\Polyglot\Go;

use Splicewire\Beam\Codegen\Polyglot\Surface\Service;

/**
 * `api/client.go`: the client, which is a field for each service.
 *
 * The client holds the runtime's client and hands it to every service, so a caller reaches a method as
 * `client.Things.ListThings(ctx, …)`. Its `Do` sends a request a builder returned, which is how a caller gets the
 * response as it came (contract section 6).
 */
final class ClientWriter
{
    /** The package comment, which this file carries for the whole package. */
    private const string PACKAGE = "Package api is the generated half of the client: a service for each domain of the API, the\n"
        .'records and enums they send and return, and for each request a builder that returns it unsent.';

    /**
     * @param  list<Service>  $services  the services that are written, in the surface's order
     * @param  string  $module  the module path the client is published under
     */
    public static function file(array $services, string $module): string
    {
        $fields = [];
        $made = [];

        foreach ($services as $service) {
            $field = Names::exported($service->domain);
            $type = Names::service($service->domain);

            array_push($fields, ...[...Docs::lines(1, "{$field} is the {$service->domain} service."), "\t{$field} *{$type}"]);
            $made[] = "\tc.{$field} = &{$type}{client: client}";
        }

        $body = [
            ...Docs::lines(0, 'Client is the API client: a field for each service.'),
            'type Client struct {',
            "\tclient *runtime.Client",
            ...($fields === [] ? [] : ['', ...$fields]),
            '}',
            '',
            ...Docs::lines(0, 'NewClient is a client whose services send through the given runtime client.'),
            'func NewClient(client *runtime.Client) *Client {',
            ...($made === [] ? ["\treturn &Client{client: client}"] : ["\tc := &Client{client: client}", ...$made, "\treturn c"]),
            '}',
            '',
            ...Docs::lines(0, 'Do sends a request a builder returned and gives back the response as it came.'),
            'func (c *Client) Do(ctx context.Context, request *runtime.Request) (*runtime.Response, error) {',
            "\treturn c.client.Do(ctx, request)",
            '}',
        ];

        return Source::file($module, ['context'], true, $body, Docs::lines(0, self::PACKAGE));
    }
}
