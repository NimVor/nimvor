package sites

import "os"

func osWriteFile(p, c string) error { return os.WriteFile(p, []byte(c), 0o644) }
func osRemove(p string)             { os.Remove(p) }
