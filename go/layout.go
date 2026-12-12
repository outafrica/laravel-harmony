// Package harmony lets Laravel Go read and write sessions shared with
// Laravel PHP and Laravel Rust.
package harmony

import (
	"encoding/json"
	"errors"
	"slices"
)

// native is the layout Laravel Go's session package encodes.
type native struct {
	Token       string         `json:"token"`
	Data        map[string]any `json:"data"`
	FlashNew    []string       `json:"flash_new"`
	FlashOld    []string       `json:"flash_old"`
	PreviousURL string         `json:"previous_url"`
}

var errLayout = errors.New("harmony: the stored session isn't a JSON object")

// toNative converts the shared layout to Laravel Go's.
func toNative(shared []byte) ([]byte, error) {
	var data map[string]any
	if err := json.Unmarshal(shared, &data); err != nil || data == nil {
		return nil, errLayout
	}

	if !validLogin(data) {
		return nil, errLayout
	}
	if bags, ok := data["errors"]; ok {
		data["errors"] = nativeErrors(bags)
	}

	n := native{Data: data}
	n.Token, _ = data["_token"].(string)
	if flash, ok := data["_flash"].(map[string]any); ok {
		n.FlashNew, n.FlashOld = names(flash["new"]), names(flash["old"])
	}
	if previous, ok := data["_previous"].(map[string]any); ok {
		n.PreviousURL, _ = previous["url"].(string)
	}
	delete(data, "_token")
	delete(data, "_flash")
	delete(data, "_previous")

	return json.Marshal(n)
}

// toShared converts Laravel Go's layout to the shared one.
func toShared(encoded []byte) ([]byte, error) {
	var n native
	if err := json.Unmarshal(encoded, &n); err != nil {
		return nil, err
	}

	data := n.Data
	if data == nil {
		data = map[string]any{}
	}
	if bags, ok := data["errors"]; ok {
		data["errors"] = sharedErrors(bags)
	}
	data["_token"] = n.Token
	data["_flash"] = map[string]any{"new": list(n.FlashNew), "old": list(n.FlashOld)}
	if n.PreviousURL != "" {
		data["_previous"] = map[string]any{"url": n.PreviousURL}
	}

	return json.Marshal(data)
}

func names(value any) []string {
	values, _ := value.([]any)
	found := []string{}
	for _, v := range values {
		if s, ok := v.(string); ok {
			found = append(found, s)
		}
	}

	return found
}

func list(values []string) []string {
	if values == nil {
		return []string{}
	}

	return values
}

// validLogin reports whether the session has no login, or one whose ID is
// written exactly as the host's user IDs are.
func validLogin(data map[string]any) bool {
	auth, ok := data["_auth"]
	if !ok {
		return true
	}
	guards, ok := auth.(map[string]any)
	if !ok {
		return false
	}
	login, ok := guards["web"]
	if !ok {
		return true
	}
	fields, _ := login.(map[string]any)
	id, _ := fields["id"].(string)

	return validID(id)
}

// fieldErrors is how Laravel Go stores one field's validation errors.
type fieldErrors struct {
	Field    string
	Messages []string
}

// nativeErrors converts PHP's error bags, {"default": {"messages": {field:
// [message]}}}, to Laravel Go's, {"default": [{Field, Messages}]}.
func nativeErrors(value any) any {
	bags, _ := value.(map[string]any)
	converted := map[string]any{}
	for name, bag := range bags {
		fields, _ := bag.(map[string]any)
		messages, _ := fields["messages"].(map[string]any)
		list := []fieldErrors{}
		for field, texts := range messages {
			list = append(list, fieldErrors{field, names(texts)})
		}
		slices.SortFunc(list, func(a, b fieldErrors) int {
			if a.Field < b.Field {
				return -1
			}

			return 1
		})
		converted[name] = list
	}

	return converted
}

func sharedErrors(value any) any {
	bags, _ := value.(map[string]any)
	converted := map[string]any{}
	for name, bag := range bags {
		messages := map[string]any{}
		fields, _ := bag.([]any)
		for _, field := range fields {
			entry, _ := field.(map[string]any)
			if name, ok := entry["Field"].(string); ok {
				messages[name] = names(entry["Messages"])
			}
		}
		converted[name] = map[string]any{"format": ":message", "messages": messages}
	}

	return converted
}
