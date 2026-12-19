# Author App

The Author App runs locally in your browser and encrypts private drafts with **age** before they leave your computer. It loads no code from the BlogSite web space.

- Installation: ZIP from the [downloads](/support/downloads), **verify the checksum**, unpack and run `node serve.mjs`.
- There are two separate keys: the **age key** (content) and the **connection key** (sign-in to BlogSite). See [Certificates and keys](/support/zertifikate-und-schluessel).
- A **hosted** variant is not equivalent to a verified local installation: whoever controls delivery can serve different code to the browser. Use the local variant for confidential content.
