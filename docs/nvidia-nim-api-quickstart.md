---
title: "NVIDIA NIM — API quickstart"
source: https://docs.api.nvidia.com/nim/docs/api-quickstart
fetched: 2026-12-12
---

> Источник: <https://docs.api.nvidia.com/nim/docs/api-quickstart>

# API Catalog Quickstart Guide

## Interacting with NIM through the API Endpoints

This Quickstart Guide shows you how to interact with a model that has been hosted as a NIM through a live [API endpoint](https://docs.api.nvidia.com/nim/docs/models), both directly through a web-based UI and through Python code.

The NIM is hosted by NVIDIA on NVIDIA's own [DGX Cloud](https://www.nvidia.com/en-us/data-center/dgx-cloud/) environment.

> 📒 NOTE: This guide uses the llama-3.1-8b-instruct model, but you can follow the same guide and use any model available in the [NVIDIA API Catalog](https://build.nvidia.com/explore/discover)

### Interacting through the web based UI

The following instructions guide you through how to interact with the Llama-3.1-8B-instruct model API using a web-based UI.

1. Visit [build.NVIDIA.com](https://build.nvidia.com/explore/discover) on your web browser.\
   This webpage shows you the full catalog of NIM microservices. You can explore by Model type or Industry, or use the search bar to find a specific NIM.

2. Within the search bar, type *llama-3* and select the *meta/llama-3.1-8B-instruct* model.

[block:image]
{
  "images": [
    {
      "image": [
        "https://files.readme.io/eb5ebd9d5807c24121019632907e36211f88291b8caca48e26e1bbc3b8c2de9d-Screenshot_2025-03-18_at_18.18.17.png",
        null,
        null
      ],
      "align": "center"
    }
  ]
}
[/block]

This will take you to the model page. You may see a warning regarding the use of 3rd Party models. Click *Acknowledge & Continue* to proceed.

3. In the *Preview* tab on the left of the page you can interact with the NIM through the web UI. Try clicking on one of the example questions, or write your own question where you are prompted to *Type text here* then click *Send*.

[block:image]
{
  "images": [
    {
      "image": [
        "https://files.readme.io/a0257ae2938023cc713037e1d236e10fd8fc3029ce626e857b25ad6fbf67115f-Screenshot_2025-03-18_at_19.59.01.png",
        null,
        null
      ],
      "align": "center"
    }
  ]
}
[/block]

Your request will be sent to the model API which is hosted on NVIDIA DGX Cloud, and the model response will appear in the *Preview*    box below your request.

### Interacting through Python

You can also interact with the *llama-3.1-8b-instruct* model API endpoint using Python. Follow the instructions below to set up an API Key and send a request to a model.

If you already have an NVIDIA Developer API Key, skip to step 4.

1. In the right hand pane of the [model page](https://build.nvidia.com/meta/llama-3_1-8b-instruct),  click *Get API Key*.

[block:image]
{
  "images": [
    {
      "image": [
        "https://files.readme.io/414f8e8a8f789a527c36766da41241066c9c49e68db7cbc359f7210f965c6ea5-Screenshot_2025-03-18_at_18.10.58.png",
        null,
        null
      ],
      "align": "center"
    }
  ]
}
[/block]

2. Enter your email ID in the pop-up window, and click Next. By signing up, you will become a member of the Developer Program.

[block:image]
{
  "images": [
    {
      "image": [
        "https://files.readme.io/57f6b1f17991fc520adfd1c05edf792b7171d23fa2c15145d75857701af474a6-Screenshot_2025-03-18_at_18.11.17.png",
        null,
        null
      ],
      "align": "center"
    }
  ]
}
[/block]

If you already have an NVIDIA Account, enter the email address associated with the account at this step. You will then be prompted to sign in.

If you do not already have an NVIDIA Account you will be prompted to set a Password. Follow the on-screen instructions to set up the account.

3. Once account set up has been completed, or you have logged in as a returning user, you will be redirected back to the model page. A pop up window will show your new API Key. Click *Copy Key*. Be sure to paste your key somewhere safe.

[block:image]
{
  "images": [
    {
      "image": [
        "https://files.readme.io/82c72670bdba7b1f8b9d45bf2392736d363e3b9d81215593843a70f3f732a55b-Screenshot_2025-03-18_at_18.21.08.png",
        null,
        null
      ],
      "align": "center"
    }
  ]
}
[/block]

4. Click the *Copy Code* button to copy the Python code given in the pane on the right. Paste that code into a Python environment or text editor.

![](https://files.readme.io/4f7c52b-image.png)

5. Within the code, replace `"API_KEY_REQUIRED_IF_EXECUTING_OUTSIDE_NGC"` with  your API key.
6. You can now run the code. Replace `"Write a limerick about the wonders of GPU computing."` with your own request to send to the model.
