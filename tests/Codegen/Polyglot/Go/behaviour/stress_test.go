package api_test

// What the client the Go emitter writes for the stress surface does when it is called. The surface
// is tests/Codegen/Polyglot/Go/StressSurface.php in splicewire/laravel-beam, and this file lives
// beside it. The emitter's proof (composer polyglot:go-client) copies it next to the generated
// package and runs it there, on each Go the client builds on.
//
// Nothing here reaches a network: every request goes to a runtime.Recorder.

import (
	"context"
	"encoding/json"
	"errors"
	"reflect"
	"strings"
	"testing"

	"github.com/splicewire/go-connector/api"
	"github.com/splicewire/go-connector/runtime"
)

const baseURL = "https://api.example.test"

var ctx = context.Background()

// A node with nothing set, as it is written.
const bare = `{"id":"","type":"","2fa":false,"children":[],"twin":null,"meta":{},"created_at":"",` +
	`"weight":0,"count":0,"anything":null,"grid":[]}`

func TestAQueryIsSentInTheDeclaredOrderWithWhatTheAPIDeclaresForAnUnsetArgument(t *testing.T) {
	client, recorder := answering(t, 200, `{"data":[{"id":"n1","type":"teal","rank":99},{"id":"n2"}]}`)

	nodes, err := client.Nodes.List(ctx, api.NodesListNodeInput{
		Scope: "mine",
		Tags:  []string{"a", "b c"},
		Where: map[string]string{"owner": "me", "kind": "x"},
	})
	noError(t, err)

	request := sent(t, recorder)
	equal(t, request.Method(), "GET")
	equal(t, request.Path(), "/nodes")
	equal(t, request.Header("Authorization"), "Bearer secret-token")
	equal(t, request.HasHeader("Content-Type"), false)
	same(t, request.Query(), pairs(
		"scope=mine", "tags[0]=a", "tags[1]=b c", "where[kind]=x", "where[owner]=me",
		"kind=dark-blue", "limit=25", "ratio=0.5", "deep=1", "rank=2",
	))

	equal(t, len(nodes), 2)
	equal(t, nodes[0].ID, "n1")
	// A value the API has added since the client was generated passes through as it is.
	equal(t, nodes[0].Type, api.Shade("teal"))
	equal(t, *nodes[0].Rank, api.Rank(99))
	same(t, nodes[1].Rank, (*api.Rank)(nil))
}

func TestASetQueryArgumentIsSentAsItIsEvenWhenItIsAZero(t *testing.T) {
	client, recorder := connected(t)

	nodes, err := client.Nodes.List(ctx, api.NodesListNodeInput{
		Scope:  "all",
		Kind:   runtime.Ptr(api.ShadeNone),
		Limit:  runtime.Ptr[int64](0),
		Ratio:  runtime.Ptr(2.0),
		Deep:   runtime.Ptr(false),
		Rank:   runtime.Ptr(api.Rank5),
		Ids:    []string{"u1"},
		Levels: []int64{3, -4},
		Filter: map[string]string{"owner": "me"},
		Cursor: runtime.Ptr("next page"),
	})
	noError(t, err)
	same(t, nodes, []api.Node{})

	same(t, sent(t, recorder).Query(), pairs(
		"scope=all", "kind=None", "limit=0", "ratio=2", "deep=0", "rank=-5",
		"ids[0]=u1", "levels[0]=3", "levels[1]=-4", "filter[owner]=me", "cursor=next page",
	))
}

func TestAPathArgumentIsOneSegmentWhateverItsType(t *testing.T) {
	client, recorder := answering(t, 200, `{"data":{"id":"n1","type":"red","2fa":true}}`)

	node, err := client.Nodes.Get(ctx, "a/b c", 7, api.ShadeABCD, api.Rank5)
	noError(t, err)

	request := sent(t, recorder)
	equal(t, request.Method(), "GET")
	equal(t, request.Path(), "/nodes/a%2Fb%20c/7/a.b%2Fc%20d/-5")
	equal(t, request.URL(), baseURL+"/nodes/a%2Fb%20c/7/a.b%2Fc%20d/-5")
	equal(t, node.ID, "n1")
	equal(t, node.Type, api.ShadeRed)
	equal(t, node.N2fa, true)
}

func TestEveryPathArgumentIsWrittenWhereItsNameIs(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.Deep(ctx, "1", "2", "3", "4", "5", "6", "7")
	noError(t, err)

	equal(t, sent(t, recorder).Path(), "/a/1/b/2/c/3/d/4/e/5/f/6/g/7")
}

func TestABoundPathArgumentIsNotAskedForAndIsSentAsItsConstant(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.GetFirstRed(ctx, "n1")
	noError(t, err)

	equal(t, sent(t, recorder).Path(), "/nodes/n1/1/red/3")
}

func TestAPathArgumentThatIsNotASegmentIsRefusedBeforeAnythingIsSent(t *testing.T) {
	client, recorder := connected(t)

	for _, node := range []string{"", ".", ".."} {
		_, err := client.Nodes.Get(ctx, node, 1, api.ShadeRed, api.Rank1)
		misconfigured(t, err, "a path argument cannot be")
	}

	unsent(t, recorder)
}

func TestAJSONBodyHoldsEveryMemberAndWhatTheAPIDeclaresForAnUnsetOne(t *testing.T) {
	client, recorder := answering(t, 200, `{"data":{"id":"n1"}}`)

	node, err := client.Nodes.Create(ctx, api.NodesCreateNodeInput{Name: "n", Kind: api.ShadeRed, Count: 2})
	noError(t, err)
	equal(t, node.ID, "n1")

	request := sent(t, recorder)
	equal(t, request.Method(), "POST")
	equal(t, request.Path(), "/nodes")
	equal(t, request.Header("Content-Type"), "application/json")
	// An unset required list or map is empty, an unset optional argument with nothing declared is
	// null, and a declared default is written as the API wrote it (1.0 stays 1.0).
	equal(t, string(request.Body), `{"children":[],"count":2,"kind":"red","label":"naïve ✓ \"q\" \\ \n",`+
		`"labels":{},"meta":{"a":1,"b":{"c":1.0}},"name":"n","parent":null,"priority":2,"ratio":1.5,`+
		`"rows":[],"size":10,"stamp":null,"strict":false,"weights":null}`)
}

func TestASetMemberIsSentAsItIsEvenWhenItIsAZero(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.Create(ctx, api.NodesCreateNodeInput{
		Name:     "<n> & co",
		Kind:     api.Shade("teal"),
		Count:    0,
		Children: []api.Node{{ID: "<c>"}},
		Labels:   map[string]string{"a": "b"},
		Priority: runtime.Ptr(api.Rank30),
		Size:     runtime.Ptr[int64](0),
		Ratio:    runtime.Ptr(0.0),
		Strict:   runtime.Ptr(true),
		Label:    runtime.Ptr(""),
		Meta:     map[string]any{"k": []int{1}},
		Rows:     []any{1, "two", nil},
		Parent:   &api.Node{ID: "p"},
		Weights:  map[string]float64{"w": 0.5},
		Stamp:    runtime.Ptr("2026-01-02T03:04:05Z"),
	})
	noError(t, err)

	body := sent(t, recorder).Body
	sameJSON(t, body, `{"children":[`+named("<c>")+`],"count":0,"kind":"teal","label":"","labels":{"a":"b"},`+
		`"meta":{"k":[1]},"name":"<n> & co","parent":`+named("p")+`,"priority":30,"ratio":0,`+
		`"rows":[1,"two",null],"size":0,"stamp":"2026-01-02T03:04:05Z","strict":true,"weights":{"w":0.5}}`)
	// The characters HTML reserves are sent as they are, in a member and inside a record alike.
	holds(t, body, `"name":"<n> & co"`)
	holds(t, body, `"id":"<c>"`)
}

func TestARecordWritesAnUnsetRequiredListAsEmptyAndLeavesOutAnUnsetOptionalOne(t *testing.T) {
	written, err := runtime.Encode(api.Node{})
	noError(t, err)
	equal(t, string(written), bare)

	// An optional member that was set is written, an empty one included.
	written, err = runtime.Encode(api.Node{
		Self:   runtime.Ptr(""),
		Parent: &api.Node{},
		Scores: map[string]float64{},
		Rank:   runtime.Ptr(api.Rank0),
	})
	noError(t, err)
	sameJSON(t, written, strings.Replace(bare, `"2fa"`, `"self":"","parent":`+bare+`,"scores":{},"rank":0,"2fa"`, 1))

	// The standard encoder is given the same members.
	written, err = json.Marshal(api.Node{})
	noError(t, err)
	sameJSON(t, written, bare)

	written, err = runtime.Encode(api.Empty{})
	noError(t, err)
	equal(t, string(written), `{}`)

	written, err = runtime.Encode(api.TheLongestRecordNameAnyoneWouldEverThinkToGiveToARecord{})
	noError(t, err)
	equal(t, string(written), `{}`)

	written, err = runtime.Encode(api.TheLongestRecordNameAnyoneWouldEverThinkToGiveToARecord{
		TheLongestFieldNameAnyoneWouldEverThinkToGive: map[string][]api.TheLongestRecordNameAnyoneWouldEverThinkToGiveToARecord{"a": {{}}},
	})
	noError(t, err)
	equal(t, string(written), `{"the_longest_field_name_anyone_would_ever_think_to_give":{"a":[{}]}}`)
}

func TestARecordWritesTheJSONItWasReadFrom(t *testing.T) {
	data := `{"id":"n1","type":"red","self":"me","2fa":true,"children":[` + named("c1") + `],` +
		`"parent":` + named("p1") + `,"twin":{"node":` + named("t1") + `},"meta":{"k":[1,{"a":null}]},` +
		`"scores":{"a":1.5},"created_at":"2026-01-02T03:04:05Z","weight":1.25,"count":3,"rank":30,` +
		`"anything":{"x":"<y>"},"grid":[[1,2],[3]]}`
	client, _ := answering(t, 200, `{"data":`+data+`}`)

	node, err := client.Nodes.Get(ctx, "n1", 1, api.ShadeRed, api.Rank1)
	noError(t, err)

	equal(t, node.ID, "n1")
	equal(t, node.Type, api.ShadeRed)
	equal(t, *node.Self, "me")
	equal(t, node.N2fa, true)
	equal(t, len(node.Children), 1)
	equal(t, node.Children[0].ID, "c1")
	equal(t, node.Parent.ID, "p1")
	equal(t, node.Twin.Node.ID, "t1")
	equal(t, string(node.Meta["k"]), `[1,{"a":null}]`)
	equal(t, node.Scores["a"], 1.5)
	equal(t, node.CreatedAt, "2026-01-02T03:04:05Z")
	equal(t, node.Weight, 1.25)
	equal(t, node.Count, 3)
	equal(t, *node.Rank, api.Rank30)
	equal(t, string(node.Anything), `{"x":"<y>"}`)
	same(t, node.Grid, [][]int64{{1, 2}, {3}})

	written, err := runtime.Encode(node)
	noError(t, err)
	sameJSON(t, written, data)
	holds(t, written, `"anything":{"x":"<y>"}`)
}

func TestAMemberOfAnotherTypeThanTheRecordDeclaresIsADecodeError(t *testing.T) {
	client, _ := answering(t, 200, `{"data":{"count":"three"}}`)

	_, err := client.Nodes.Get(ctx, "n1", 1, api.ShadeRed, api.Rank1)

	held := failed(t, err, runtime.KindDecode)
	equal(t, held.Response.Status, 200)
}

func TestABoundArgumentTakesItsConstant(t *testing.T) {
	client, recorder := connected(t)
	input := api.NodesListNodeInput{Scope: "all"}

	_, err := client.Nodes.ListDeep(ctx, input)
	noError(t, err)

	same(t, sent(t, recorder).Query(), pairs("scope=all", "kind=red", "limit=5", "ratio=2", "deep=1", "rank=30"))
	// The method fixed its own copy: the caller's input is as it was.
	same(t, input, api.NodesListNodeInput{Scope: "all"})
}

func TestABoundArgumentSetToItsConstantIsSentAndSetToAnotherValueIsRefused(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.ListDeep(ctx, api.NodesListNodeInput{
		Scope: "all",
		Deep:  runtime.Ptr(true),
		Kind:  runtime.Ptr(api.ShadeRed),
		Limit: runtime.Ptr[int64](5),
		Ratio: runtime.Ptr(2.0),
		Rank:  runtime.Ptr(api.Rank30),
	})
	noError(t, err)
	same(t, sent(t, recorder).Query(), pairs("scope=all", "kind=red", "limit=5", "ratio=2", "deep=1", "rank=30"))

	for name, input := range map[string]api.NodesListNodeInput{
		"Scope": {Scope: "mine"},
		"Deep":  {Scope: "all", Deep: runtime.Ptr(false)},
		"Kind":  {Scope: "all", Kind: runtime.Ptr(api.ShadeDarkBlue)},
		"Limit": {Scope: "all", Limit: runtime.Ptr[int64](6)},
		"Ratio": {Scope: "all", Ratio: runtime.Ptr(2.5)},
		"Rank":  {Scope: "all", Rank: runtime.Ptr(api.Rank3)},
	} {
		_, err := client.Nodes.ListDeep(ctx, input)
		misconfigured(t, err, name+" is fixed by this method and was set to another value")
	}

	equal(t, len(recorder.Requests()), 1)
}

func TestABoundMemberIsSentAsItsConstant(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.CreateStrict(ctx, api.NodesCreateNodeInput{Name: "n", Kind: api.ShadeRed, Count: 1})
	noError(t, err)

	sent := members(t, sent(t, recorder).Body)
	for name, want := range map[string]string{"strict": `true`, "size": `3`, "ratio": `0.25`, "priority": `1`, "label": `"x"`} {
		equal(t, string(sent[name]), want)
	}

	_, err = client.Nodes.CreateStrict(ctx, api.NodesCreateNodeInput{Name: "n", Label: runtime.Ptr("y")})
	misconfigured(t, err, "Label is fixed by this method and was set to another value")
	equal(t, len(recorder.Requests()), 1)
}

func TestABoundRequiredMemberHasToHoldItsConstant(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.CreateFixed(ctx, api.NodesCreateNodeInput{Name: "fixed", Kind: api.ShadeDarkBlue, Count: 7})
	noError(t, err)

	sent := members(t, sent(t, recorder).Body)
	for name, want := range map[string]string{"name": `"fixed"`, "kind": `"dark-blue"`, "count": `7`} {
		equal(t, string(sent[name]), want)
	}

	for name, input := range map[string]api.NodesCreateNodeInput{
		"Name":  {Kind: api.ShadeDarkBlue, Count: 7},
		"Kind":  {Name: "fixed", Kind: api.ShadeRed, Count: 7},
		"Count": {Name: "fixed", Kind: api.ShadeDarkBlue, Count: 8},
	} {
		_, err := client.Nodes.CreateFixed(ctx, input)
		misconfigured(t, err, name+" is fixed by this method and was set to another value")
	}

	equal(t, len(recorder.Requests()), 1)
}

func TestACollapsedBodyIsItsOneArgument(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.Replace(ctx, "n1", api.NodesReplaceNodeInput{Request: api.Node{ID: "n1"}})
	noError(t, err)
	_, err = client.Nodes.Patch(ctx, "n1", api.NodesPatchNodeInput{})
	noError(t, err)
	_, err = client.Nodes.Patch(ctx, "n1", api.NodesPatchNodeInput{Changes: map[string]any{"name": "<x>"}})
	noError(t, err)
	_, err = client.Nodes.Bulk(ctx, api.NodesBulkNodeInput{})
	noError(t, err)
	_, err = client.Nodes.Bulk(ctx, api.NodesBulkNodeInput{Nodes: []api.Node{{ID: "n1"}, {ID: "n2"}}})
	noError(t, err)
	_, err = client.Nodes.Index(ctx, api.NodesIndexNodeInput{})
	noError(t, err)
	_, err = client.Nodes.Index(ctx, api.NodesIndexNodeInput{Entries: map[string]string{"a": "b"}})
	noError(t, err)

	requests := recorder.Requests()
	equal(t, len(requests), 7)

	equal(t, requests[0].Method(), "PUT")
	equal(t, requests[0].Path(), "/nodes/n1")
	equal(t, requests[0].Header("Content-Type"), "application/json")
	equal(t, string(requests[0].Body), named("n1"))

	equal(t, requests[1].Method(), "PATCH")
	equal(t, string(requests[1].Body), `{"touched":true}`)
	equal(t, string(requests[2].Body), `{"name":"<x>"}`)

	equal(t, requests[3].Path(), "/nodes/bulk")
	equal(t, string(requests[3].Body), `[]`)
	equal(t, string(requests[4].Body), `[`+named("n1")+`,`+named("n2")+`]`)

	equal(t, requests[5].Path(), "/nodes/index")
	equal(t, string(requests[5].Body), `{}`)
	equal(t, string(requests[6].Body), `{"a":"b"}`)
}

func TestAPathArgumentABodyRepeatsIsSentInBoth(t *testing.T) {
	client, recorder := answering(t, 200, `{"ok":"yes","more":[1]}`)

	found, err := client.Nodes.Touch(ctx, "a b", 4, api.NodesTouchNodeInput{})
	noError(t, err)
	equal(t, string(found), `{"ok":"yes","more":[1]}`)

	request := sent(t, recorder)
	equal(t, request.Path(), "/nodes/a%20b/touch/4")
	equal(t, string(request.Body), `{"input":"a b","note":null,"request":4}`)
}

func TestAResultWithoutAMemberItsMethodRequiresIsADecodeError(t *testing.T) {
	client, recorder := answering(t, 200, `{"ok":""}`)

	_, err := client.Nodes.Touch(ctx, "a", 1, api.NodesTouchNodeInput{Note: runtime.Ptr("n")})

	held := failed(t, err, runtime.KindDecode)
	equal(t, held.Message, "the response requires a non-empty string at ok")
	equal(t, held.Response.Status, 200)
	equal(t, string(sent(t, recorder).Body), `{"input":"a","note":"n","request":1}`)
}

func TestAnUploadIsOnePartForEachValueInTheDeclaredOrder(t *testing.T) {
	input := api.NodesUploadNodeInput{
		File:  runtime.File{Name: "a.txt", Content: []byte("hello")},
		Level: 3,
		Kinds: []api.Shade{api.ShadeRed, api.ShadeNone},
		Extra: []any{"x", 2},
	}

	same(t, parts(api.NodesUploadNodeRequest("n1", input)), []string{
		"id=n1", "file=a.txt (application/octet-stream) hello", "mode=fast", "level=3", "kind=red",
		"kinds=red", "kinds=None", "extra=x", "extra=2",
	})

	input.File.ContentType = "text/plain"
	input.Caption = runtime.Ptr("a caption")
	input.Mode = runtime.Ptr("slow")
	input.Kind = runtime.Ptr(api.ShadeDarkBlue)
	input.Ratios = []float64{0.5, 2}
	input.More = []any{"y"}

	same(t, parts(api.NodesUploadNodeRequest("n1", input)), []string{
		"id=n1", "file=a.txt (text/plain) hello", "caption=a caption", "mode=slow", "level=3",
		"kind=dark-blue", "kinds=red", "kinds=None", "ratios=0.5", "ratios=2", "extra=x", "extra=2", "more=y",
	})

	client, recorder := connected(t)
	response, err := client.Nodes.Upload(ctx, "n1", input)
	noError(t, err)
	equal(t, response.Status, 200)

	request := sent(t, recorder)
	equal(t, request.Method(), "POST")
	equal(t, request.Path(), "/nodes/n1/files")
	built := api.NodesUploadNodeRequest("n1", input)
	equal(t, request.Header("Content-Type"), built.ContentType())
	equal(t, strings.HasPrefix(built.ContentType(), "multipart/form-data; boundary="), true)
	equal(t, string(request.Body), string(built.Body()))
}

func TestAPartThatHasNoOneSpellingIsRefusedBeforeAnythingIsSent(t *testing.T) {
	client, recorder := connected(t)

	_, err := client.Nodes.Upload(ctx, "n1", api.NodesUploadNodeInput{
		File:  runtime.File{Name: "a.txt"},
		Extra: []any{1.5},
	})

	misconfigured(t, err, "the part extra cannot hold a fraction")
	unsent(t, recorder)
}

func TestABoundPartHasToHoldItsConstant(t *testing.T) {
	client, recorder := connected(t)
	file := runtime.File{Name: "a.txt", Content: []byte("hello")}

	_, err := client.Nodes.UploadFast(ctx, "n1", api.NodesUploadNodeInput{File: file, Level: 2})
	noError(t, err)

	fast := api.NodesUploadNodeRequest("n1", api.NodesUploadNodeInput{File: file, Level: 2, Mode: runtime.Ptr("fast")})
	equal(t, string(sent(t, recorder).Body), string(fast.Body()))

	_, err = client.Nodes.UploadFast(ctx, "n1", api.NodesUploadNodeInput{File: file, Level: 3})
	misconfigured(t, err, "Level is fixed by this method and was set to another value")
	_, err = client.Nodes.UploadFast(ctx, "n1", api.NodesUploadNodeInput{File: file, Level: 2, Mode: runtime.Ptr("slow")})
	misconfigured(t, err, "Mode is fixed by this method and was set to another value")

	equal(t, len(recorder.Requests()), 1)
}

func TestADeclaredRefusalIsReachedAsItsRecord(t *testing.T) {
	client, _ := answering(t, 422, `{"code":"taken","detail":"The name is taken."}`)

	_, err := client.Nodes.Create(ctx, api.NodesCreateNodeInput{Name: "n", Kind: api.ShadeRed})

	held := failed(t, err, runtime.KindRefusal)
	equal(t, held.Status(), 422)
	equal(t, err.Error(), "splicewire: the request was refused (422)")

	var problem *api.Problem
	if !errors.As(err, &problem) {
		t.Fatalf("the error does not hold the refusal: %v", err)
	}
	equal(t, problem.Code, "taken")
	equal(t, *problem.Detail, "The name is taken.")
	equal(t, problem.Error(), "splicewire: the request was refused (Problem)")

	again, ok := runtime.AsRefusal[api.Problem](err)
	equal(t, ok, true)
	equal(t, again, problem)

	// The other refusal the request declares requires no member.
	client, _ = answering(t, 409, `{}`)
	_, err = client.Nodes.CreateStrict(ctx, api.NodesCreateNodeInput{Name: "n", Kind: api.ShadeRed})
	equal(t, failed(t, err, runtime.KindRefusal).Status(), 409)
	conflict, ok := runtime.AsRefusal[api.Problem](err)
	equal(t, ok, true)
	equal(t, conflict.Code, "")
}

func TestAResponseThatIsNoDeclaredRefusalIsAnAPIError(t *testing.T) {
	for _, answer := range []struct {
		status int
		body   string
	}{
		{422, `{"code":"taken"}`},
		{422, `["code","detail"]`},
		{500, `{"code":"taken","detail":"The name is taken."}`},
	} {
		client, _ := answering(t, answer.status, answer.body)
		_, err := client.Nodes.Create(ctx, api.NodesCreateNodeInput{Name: "n", Kind: api.ShadeRed})

		equal(t, failed(t, err, runtime.KindAPI).Status(), answer.status)
		var problem *api.Problem
		equal(t, errors.As(err, &problem), false)
	}

	// A request that declares no refusal has none, whatever the body.
	client, _ := answering(t, 422, `{"code":"taken","detail":"The name is taken."}`)
	_, err := client.Nodes.Get(ctx, "n1", 1, api.ShadeRed, api.Rank1)
	failed(t, err, runtime.KindAPI)
}

func TestEachKindOfResultIsReadFromTheResponse(t *testing.T) {
	// The response as it came.
	client, _ := answering(t, 204, ``)
	response, err := client.Nodes.Delete(ctx, "n1")
	noError(t, err)
	equal(t, response.Status, 204)

	// A list of records, which is empty when there is no data.
	client, _ = answering(t, 200, `{"data":null}`)
	nodes, err := client.Nodes.List(ctx, api.NodesListNodeInput{})
	noError(t, err)
	same(t, nodes, []api.Node{})

	// Untyped JSON: the whole body as it arrived.
	client, recorder := answering(t, 200, `{"a":[1,2.0]}`)
	whole, err := client.Nodes.Wide(ctx, api.NodesWideNodeInput{One: "1", Two: "2", Eight: "8"})
	noError(t, err)
	equal(t, string(whole), `{"a":[1,2.0]}`)
	equal(t, string(sent(t, recorder).Body), `{"eight":"8","five":"","four":"","one":"1","seven":"","six":"","three":"","two":"2"}`)

	// Untyped JSON at a path, and an empty list for what is neither a list nor an object.
	client, _ = answering(t, 200, `{"data":[{"id":1}],"meta":{}}`)
	clients, err := client.OAuth2Clients.List(ctx)
	noError(t, err)
	equal(t, string(clients), `[{"id":1}]`)

	client, _ = answering(t, 200, `{"data":"text"}`)
	clients, err = client.OAuth2Clients.List(ctx)
	noError(t, err)
	equal(t, string(clients), `[]`)

	// A string: the whole body, or the value at a path.
	client, _ = answering(t, 200, `"https://example.test/a"`)
	link, err := client.Nodes.Link(ctx, "n1")
	noError(t, err)
	equal(t, link, "https://example.test/a")

	client, _ = answering(t, 200, `{"data":{"url":"https://example.test/b"}}`)
	link, err = client.Nodes.LinkURL(ctx, "n1")
	noError(t, err)
	equal(t, link, "https://example.test/b")

	client, _ = answering(t, 200, `{"data":{}}`)
	_, err = client.Nodes.LinkURL(ctx, "n1")
	equal(t, failed(t, err, runtime.KindDecode).Message, "the response requires a non-empty string at data.url")
}

func TestABuilderReturnsTheRequestAMethodSends(t *testing.T) {
	client, recorder := connected(t)

	request := api.NodesDeleteNodeRequest("n 1")
	equal(t, request.Method(), runtime.MethodDelete)
	equal(t, request.Path(), "/nodes/n%201")
	noError(t, request.Err())

	response, err := client.Do(ctx, request)
	noError(t, err)
	equal(t, response.Status, 200)
	_, err = client.Nodes.Delete(ctx, "n 1")
	noError(t, err)

	requests := recorder.Requests()
	equal(t, len(requests), 2)
	equal(t, requests[0].Method(), "DELETE")
	equal(t, requests[0].URL(), baseURL+"/nodes/n%201")
	equal(t, requests[1].URL(), requests[0].URL())

	create := api.NodesCreateNodeRequest(api.NodesCreateNodeInput{})
	equal(t, len(create.Refusals()), 2)
	equal(t, create.Refusals()[0].Status(), 409)
	equal(t, len(create.Refusals()[0].Required()), 0)
	equal(t, create.Refusals()[1].Status(), 422)
	same(t, create.Refusals()[1].Required(), []string{"code", "detail"})

	// A builder never fails: what is wrong with a request is kept until it is sent.
	equal(t, api.NodesDeleteNodeRequest("").Err() != nil, true)
}

func TestNamesGoKeepsForItselfAreStillReached(t *testing.T) {
	client, recorder := answering(t, 200, `{"data":{"ok":"yes"}}`)

	found, err := client.Select.Pick(ctx, "1", "2", "3", "4", "5", "6", "7", "8", "9", "10", "11", "12", "13", "14",
		"15", "16", "17", api.SelectPickInput{Input: runtime.Ptr("in")})
	noError(t, err)
	equal(t, string(found), `{"ok":"yes"}`)

	request := sent(t, recorder)
	equal(t, request.Path(), "/select/1/2/3/4/5/6/7/8/9/10/11/12/13/14/15/16/17")
	same(t, request.Query(), pairs("input=in"))

	client, recorder = connected(t)
	_, err = client.Select.Loop(ctx, api.SelectLoopInput{
		Type:        runtime.Ptr("t"),
		Error:       runtime.Ptr("e"),
		S:           runtime.Ptr("s"),
		JSON:        runtime.Ptr("j"),
		N2fa:        runtime.Ptr("2"),
		ID:          runtime.Ptr("i"),
		APIURL:      runtime.Ptr("a"),
		UserID:      runtime.Ptr("u"),
		HTTPURI:     runtime.Ptr("h"),
		MarshalJSON: runtime.Ptr("m"),
	})
	noError(t, err)

	sent := members(t, sent(t, recorder).Body)
	equal(t, len(sent), 30)
	for name, want := range map[string]string{
		"type": `"t"`, "error": `"e"`, "s": `"s"`, "json": `"j"`, "2fa": `"2"`, "id": `"i"`, "api_url": `"a"`,
		"user_id": `"u"`, "http_uri": `"h"`, "marshal_json": `"m"`, "func": `null`, "context": `null`, "nil": `null`,
	} {
		equal(t, string(sent[name]), want)
	}
}

func TestAMethodNamedForAWordOfGoIsCalledLikeAnyOther(t *testing.T) {
	client, recorder := connected(t)
	methods := []func(context.Context) (*runtime.Response, error){
		client.Select.Type, client.Select.Default, client.Select.Func, client.Select.Go, client.Select.Range,
		client.Select.String, client.Select.Error, client.Select.Len, client.Select.New, client.Select.Init,
		client.Select.Main, client.Select.Is, client.Select.As, client.Select.Unwrap, client.Select.Seek,
		client.Select.Format, client.Select.Scan, client.Select.ReadFrom, client.Select.WriteTo, client.Select.Do,
		client.Select.Close,
	}

	for _, method := range methods {
		response, err := method(ctx)
		noError(t, err)
		equal(t, response.Status, 200)
	}

	requests := recorder.Requests()
	equal(t, len(requests), len(methods))
	for _, request := range requests {
		equal(t, request.Method(), "GET")
		equal(t, request.Path(), "/select/type")
	}
}

func TestAWireKeyThatIsNoGoNameIsReadAndWrittenAsItIs(t *testing.T) {
	data := `{"$id":"h1","error":"e","marshal_json":"m","api_url":"a","user_id":"u1","http_uri":"h","type":"t",` +
		`"func":"f","a b":"ab","x!#$%&()*+-./:;<=>?@[]^_{|}~y":"xy","tags":[],"extra":{"k":1},"items":["i"]}`
	client, recorder := answering(t, 200, `{"data":`+data+`}`)

	hazard, err := client.APIKeys.GetByID(ctx, "k", "u", "x")
	noError(t, err)

	equal(t, sent(t, recorder).Path(), "/api-keys/k/u/x")
	equal(t, hazard.ID, "h1")
	equal(t, hazard.Error_, "e")
	equal(t, *hazard.MarshalJSON_, "m")
	equal(t, hazard.APIURL, "a")
	equal(t, *hazard.UserID, "u1")
	equal(t, hazard.HTTPURI, "h")
	equal(t, hazard.Type, "t")
	equal(t, hazard.Func, "f")
	equal(t, hazard.AB, "ab")
	equal(t, hazard.XY, "xy")
	same(t, hazard.Items, []string{"i"})

	// A set optional list is written even when it is empty.
	written, err := runtime.Encode(hazard)
	noError(t, err)
	sameJSON(t, written, data)

	written, err = runtime.Encode(api.Hazard{})
	noError(t, err)
	sameJSON(t, written, `{"$id":"","error":"","api_url":"","http_uri":"","type":"","func":"","a b":"",`+
		`"x!#$%&()*+-./:;<=>?@[]^_{|}~y":"","items":[]}`)

	// A record the surface lists as a refusal is an error, whatever its fields are called.
	var refusal error = &hazard
	equal(t, refusal.Error(), "splicewire: the request was refused (Hazard)")

	client, _ = answering(t, 200, `{"data":{"http_url":"https://example.test/c"}}`)
	link, err := client.APIKeys.GetHTTPURL(ctx, "k", "u", "x")
	noError(t, err)
	equal(t, link, "https://example.test/c")
}

func TestAnEnumConstantHoldsTheValueTheAPIDeclares(t *testing.T) {
	equal(t, api.ShadeRed, "red")
	equal(t, api.ShadeDarkBlue, "dark-blue")
	equal(t, api.Shade15x, "15x")
	equal(t, api.ShadeNone, "None")
	equal(t, api.ShadeABCD, "a.b/c d")
	equal(t, api.ShadeType, "type")
	equal(t, api.ShadeNil, "nil")
	equal(t, api.ShadeAPIURL, "api_url")
	equal(t, api.ShadeNaVeQ, "naïve \"q\" \\ \n")
	equal(t, api.Rank1, 1)
	equal(t, api.Rank30, 30)
	equal(t, api.Rank5, -5)
	equal(t, api.Rank0, 0)

	written, err := runtime.Encode([]any{api.ShadeNaVeQ, api.Rank5})
	noError(t, err)
	equal(t, string(written), `["naïve \"q\" \\ \n",-5]`)
}

// connected is a generated client that sends through a new recorder.
func connected(t *testing.T) (*api.Client, *runtime.Recorder) {
	t.Helper()
	recorder := runtime.NewRecorder()
	client, err := runtime.New(baseURL, runtime.WithToken("secret-token"), runtime.WithHTTPClient(recorder))
	noError(t, err)
	return api.NewClient(client), recorder
}

// answering is a generated client whose next request is answered with this status and body.
func answering(t *testing.T, status int, body string) (*api.Client, *runtime.Recorder) {
	t.Helper()
	client, recorder := connected(t)
	recorder.Answer(runtime.NewResponse(status, []byte(body)))
	return client, recorder
}

// sent is the one request a recorder was given.
func sent(t *testing.T, recorder *runtime.Recorder) runtime.Recorded {
	t.Helper()
	requests := recorder.Requests()
	if len(requests) != 1 {
		t.Fatalf("%d requests were sent, and one was expected", len(requests))
	}
	return requests[0]
}

// unsent checks that a recorder was given nothing.
func unsent(t *testing.T, recorder *runtime.Recorder) {
	t.Helper()
	if requests := recorder.Requests(); len(requests) != 0 {
		t.Fatalf("%d requests were sent, and none was expected", len(requests))
	}
}

// failed checks that an error is one of the five kinds, and returns it.
func failed(t *testing.T, err error, kind runtime.Kind) *runtime.Error {
	t.Helper()
	if err == nil {
		t.Fatalf("there was no error, and a %s error was expected", kind)
	}
	var held *runtime.Error
	if !errors.As(err, &held) {
		t.Fatalf("the error is not a *runtime.Error: %v", err)
	}
	if held.Kind != kind {
		t.Fatalf("the error is a %s error, and a %s error was expected: %v", held.Kind, kind, err)
	}
	return held
}

// misconfigured checks that an error is a configuration error whose message holds this text.
func misconfigured(t *testing.T, err error, part string) {
	t.Helper()
	held := failed(t, err, runtime.KindConfiguration)
	if !strings.Contains(held.Message, part) {
		t.Fatalf("the message %q does not hold %q", held.Message, part)
	}
}

// pairs is query arguments written as name=value.
func pairs(written ...string) []runtime.Pair {
	held := make([]runtime.Pair, 0, len(written))
	for _, pair := range written {
		name, value, _ := strings.Cut(pair, "=")
		held = append(held, runtime.Pair{Name: name, Value: value})
	}
	return held
}

// parts is the parts of a multipart request, each written as name=content. A file part is written
// with its file name and its media type before its content.
func parts(request *runtime.Request) []string {
	var written []string
	for _, part := range request.Parts() {
		content := string(part.Content)
		if part.FileName != "" {
			content = part.FileName + " (" + part.ContentType + ") " + content
		}
		written = append(written, part.Name+"="+content)
	}
	return written
}

// members is the members of a JSON object, each as the text it was sent in.
func members(t *testing.T, body []byte) map[string]json.RawMessage {
	t.Helper()
	var held map[string]json.RawMessage
	if err := json.Unmarshal(body, &held); err != nil {
		t.Fatalf("%q is not a JSON object: %v", body, err)
	}
	return held
}

// named is a node with nothing set but its id, as it is written.
func named(id string) string {
	return strings.Replace(bare, `"id":""`, `"id":"`+id+`"`, 1)
}

func noError(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
}

func equal[T comparable](t *testing.T, got, want T) {
	t.Helper()
	if got != want {
		t.Fatalf("got %#v, want %#v", got, want)
	}
}

func same(t *testing.T, got, want any) {
	t.Helper()
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %#v, want %#v", got, want)
	}
}

// holds checks that a body holds this text, byte for byte.
func holds(t *testing.T, body []byte, part string) {
	t.Helper()
	if !strings.Contains(string(body), part) {
		t.Fatalf("%s does not hold %s", body, part)
	}
}

// sameJSON checks that two JSON texts hold the same value.
func sameJSON(t *testing.T, got []byte, want string) {
	t.Helper()
	var gotValue, wantValue any
	if err := json.Unmarshal(got, &gotValue); err != nil {
		t.Fatalf("%q is not JSON: %v", got, err)
	}
	if err := json.Unmarshal([]byte(want), &wantValue); err != nil {
		t.Fatalf("%q is not JSON: %v", want, err)
	}
	if !reflect.DeepEqual(gotValue, wantValue) {
		t.Fatalf("got %s, want %s", got, want)
	}
}
