# Author App as a Static Web App

Optionally, the Author App can run as a static site on Azure Static Web Apps – **separate from the BlogSite web space**. The repository contains a Bicep template (`infra/author-app-static`) and a manually triggered workflow. Nothing is deployed automatically.

The site is served with a strict Content Security Policy and Subresource Integrity; connections are allowed only to explicitly configured BlogSite addresses. Note the limitation of the hosted variant under [Author App](/support/author-app).
