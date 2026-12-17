---
title: "sherpa-onnx — speaker identification, Rust API (embedding extractor, manager, cosine similarity, offline diarization) and the list of embedding models"
source: https://k2-fsa.github.io/sherpa/onnx/speaker-identification/index.html
fetched: 2026-12-17
---

> Источник: <https://k2-fsa.github.io/sherpa/onnx/speaker-identification/index.html>

.. _onnx-speaker-identification:

Speaker Identification
======================

This page describes how to use `sherpa-onnx`_ for speaker identification.

Please first follow :ref:`install_sherpa_onnx` and/or :ref:`install_sherpa_onnx_python`
to install `sherpa-onnx`_ before you continue.


Pre-trained models can be found at `<https://github.com/k2-fsa/sherpa-onnx/releases/tag/speaker-recongition-models>`_

.. hint::

   You can find Android APKs for each model at the following page

   `<https://k2-fsa.github.io/sherpa/onnx/speaker-identification/apk.html>`_

See `<https://github.com/k2-fsa/sherpa-onnx/tree/master/python-api-examples>`_
for usage examples.

---

.. _sherpa-onnx-rust-api:

Rust API
========

In this section, we describe how to use the `Rust <https://github.com/k2-fsa/sherpa-onnx/tree/master/rust-api-examples>`_ API of ``sherpa-onnx``.

The Rust crate lives in the `sherpa-onnx repository <https://github.com/k2-fsa/sherpa-onnx/tree/master/sherpa-onnx/rust>`_ and is published on crates.io as
`sherpa-onnx <https://crates.io/crates/sherpa-onnx>`_. API documentation is
available at `docs.rs <https://docs.rs/sherpa-onnx>`_.

We also provide a collection of runnable examples in
`rust-api-examples <https://github.com/k2-fsa/sherpa-onnx/tree/master/rust-api-examples>`_.

.. toctree::
   :maxdepth: 5

   ./install.rst
   ./advanced-install.rst
   ./examples/index.rst

---

.. _install_sherpa_onnx_rust:

Install the Rust crate
======================

For most users, the recommended setup is the default one:

- depend on ``sherpa-onnx`` normally
- use the crate's default ``static`` feature
- let the build script download matching native libraries automatically

You usually do not need to configure Rust linking details manually.

Add it to your project
----------------------

Use the default dependency in your ``Cargo.toml``:

.. parsed-literal::

  [dependencies]
  |sherpa_onnx_crate_dependency|

The crate's default feature set enables ``static`` linking.

.. hint::

   During the first build, the matching native ``sherpa-onnx`` libraries may be
   downloaded automatically for your platform. This is the expected behavior for
   the default Rust setup.

Check that the installation works
---------------------------------

We provide a small Rust example that prints the ``sherpa-onnx`` version.

First, clone the repository and enter the Rust examples directory:

.. code-block:: bash

  git clone https://github.com/k2-fsa/sherpa-onnx
  cd sherpa-onnx/rust-api-examples

Then run:

.. code-block:: bash

  cargo run --example version

It should print something like:

.. parsed-literal::

  |sherpa_onnx_version_output|
  Git SHA1: ...
  Git date: ...

The ``version`` example is implemented in
`rust-api-examples/examples/version.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/version.rs>`_
and prints:

.. code-block:: rust

  println!("Version : {}", sherpa_onnx::version());
  println!("Git SHA1: {}", sherpa_onnx::git_sha1());
  println!("Git date: {}", sherpa_onnx::git_date());

You can also use the helper script:

.. code-block:: bash

  ./run-version.sh

Once this works, your Rust installation is ready to run the other examples in
``rust-api-examples``.

Where to go next
----------------

Please see
`rust-api-examples <https://github.com/k2-fsa/sherpa-onnx/tree/master/rust-api-examples>`_
for more examples.

If you want to use shared libraries, provide your own native library directory,
or enable microphone examples, please see :ref:`install_sherpa_onnx_rust_advanced`.

---

speaker_embedding_extractor
===========================

Compute a speaker embedding vector from a WAV file.

Source file
-----------

`rust-api-examples/examples/speaker_embedding_extractor.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/speaker_embedding_extractor.rs>`_

How to run
----------

The recommended way is to use the helper script(s) provided in
``rust-api-examples`` because they download or point to the required models and test files automatically when needed.

Helper script(s)
^^^^^^^^^^^^^^^^

`run-speaker-embedding-extractor.sh <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/run-speaker-embedding-extractor.sh>`_

.. code-block:: bash

  ./run-speaker-embedding-extractor.sh

Run it directly with Cargo
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: bash

  cargo run --example speaker_embedding_extractor

---

speaker_embedding_manager
=========================

Register speakers, search for matches, verify identities, and remove speakers using embeddings.

Source file
-----------

`rust-api-examples/examples/speaker_embedding_manager.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/speaker_embedding_manager.rs>`_

How to run
----------

The recommended way is to use the helper script(s) provided in
``rust-api-examples`` because they download or point to the required models and test files automatically when needed.

Helper script(s)
^^^^^^^^^^^^^^^^

`run-speaker-embedding-manager.sh <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/run-speaker-embedding-manager.sh>`_

.. code-block:: bash

  ./run-speaker-embedding-manager.sh

Run it directly with Cargo
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: bash

  cargo run --example speaker_embedding_manager

---

```rust
use sherpa_onnx::{
    SpeakerEmbeddingExtractor, SpeakerEmbeddingExtractorConfig, SpeakerEmbeddingManager, Wave,
};

fn compute_embedding(extractor: &SpeakerEmbeddingExtractor, filename: &str) -> Vec<f32> {
    let wave = Wave::read(filename).unwrap_or_else(|| panic!("Failed to read {}", filename));
    let stream = extractor.create_stream().expect("Failed to create stream");
    stream.accept_waveform(wave.sample_rate(), wave.samples());
    stream.input_finished();

    if !extractor.is_ready(&stream) {
        panic!("The input wave file {} is too short!", filename);
    }

    extractor
        .compute(&stream)
        .unwrap_or_else(|| panic!("Failed to compute embedding for {}", filename))
}

fn main() {
    let config = SpeakerEmbeddingExtractorConfig {
        model: Some("./3dspeaker_speech_campplus_sv_zh-cn_16k-common.onnx".into()),
        num_threads: 1,
        debug: true,
        provider: Some("cpu".into()),
    };

    let extractor = SpeakerEmbeddingExtractor::create(&config)
        .expect("Failed to create SpeakerEmbeddingExtractor");
    let manager = SpeakerEmbeddingManager::create(extractor.dim())
        .expect("Failed to create SpeakerEmbeddingManager");

    let spk1 = vec![
        compute_embedding(&extractor, "./sr-data/enroll/fangjun-sr-1.wav"),
        compute_embedding(&extractor, "./sr-data/enroll/fangjun-sr-2.wav"),
        compute_embedding(&extractor, "./sr-data/enroll/fangjun-sr-3.wav"),
    ];
    let spk2 = vec![
        compute_embedding(&extractor, "./sr-data/enroll/leijun-sr-1.wav"),
        compute_embedding(&extractor, "./sr-data/enroll/leijun-sr-2.wav"),
    ];

    assert!(manager.add_list("fangjun", &spk1));
    assert!(manager.contains("fangjun"));

    let flattened_spk2: Vec<f32> = spk2.iter().flat_map(|v| v.iter().copied()).collect();
    assert!(manager.add_list_flattened("leijun", &flattened_spk2));
    assert!(manager.contains("leijun"));
    assert_eq!(manager.num_speakers(), 2);

    println!("Registered speakers: {:?}", manager.get_all_speakers());

    let v1 = compute_embedding(&extractor, "./sr-data/test/fangjun-test-sr-1.wav");
    let v2 = compute_embedding(&extractor, "./sr-data/test/leijun-test-sr-1.wav");
    let v3 = compute_embedding(&extractor, "./sr-data/test/liudehua-test-sr-1.wav");

    let threshold = 0.6;

    println!(
        "fangjun-test-sr-1.wav => {}",
        manager.search(&v1, threshold).unwrap_or_else(|| "unknown".to_string())
    );
    println!(
        "leijun-test-sr-1.wav => {}",
        manager.search(&v2, threshold).unwrap_or_else(|| "unknown".to_string())
    );
    println!(
        "liudehua-test-sr-1.wav => {}",
        manager.search(&v3, threshold).unwrap_or_else(|| "unknown".to_string())
    );

    let best_matches = manager.get_best_matches(&v1, threshold, 2);
    println!("Best matches for fangjun-test-sr-1.wav: {:?}", best_matches);

    println!("fangjun verification for v1: {}", manager.verify("fangjun", &v1, threshold));
    println!("fangjun verification for v2: {}", manager.verify("fangjun", &v2, threshold));

    assert!(manager.remove("fangjun"));
    println!("After removing fangjun: {:?}", manager.get_all_speakers());

    assert!(manager.remove("leijun"));
    println!("After removing leijun: {:?}", manager.get_all_speakers());
}
```

---

speaker_embedding_cosine_similarity
===================================

Compute cosine similarity scores between three speaker embeddings.

Source file
-----------

`rust-api-examples/examples/speaker_embedding_cosine_similarity.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/speaker_embedding_cosine_similarity.rs>`_

How to run
----------

The recommended way is to use the helper script(s) provided in
``rust-api-examples`` because they download or point to the required models and test files automatically when needed.

Helper script(s)
^^^^^^^^^^^^^^^^

`run-speaker-embedding-cosine-similarity.sh <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/run-speaker-embedding-cosine-similarity.sh>`_

.. code-block:: bash

  ./run-speaker-embedding-cosine-similarity.sh

Run it directly with Cargo
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: bash

  cargo run --example speaker_embedding_cosine_similarity

---

offline_speaker_diarization
===========================

Run offline speaker diarization with pyannote segmentation and 3D-Speaker embeddings.

Source file
-----------

`rust-api-examples/examples/offline_speaker_diarization.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/offline_speaker_diarization.rs>`_

How to run
----------

The recommended way is to use the helper script(s) provided in
``rust-api-examples`` because they download or point to the required models and test files automatically when needed.

Helper script(s)
^^^^^^^^^^^^^^^^

`run-offline-speaker-diarization.sh <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/run-offline-speaker-diarization.sh>`_

.. code-block:: bash

  ./run-offline-speaker-diarization.sh

Run it directly with Cargo
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: bash

  cargo run --example offline_speaker_diarization

---

spoken_language_identification
==============================

Identify the spoken language in a WAV file using a Whisper-based model.

Source file
-----------

`rust-api-examples/examples/spoken_language_identification.rs <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/examples/spoken_language_identification.rs>`_

How to run
----------

The recommended way is to use the helper script(s) provided in
``rust-api-examples`` because they download or point to the required models and test files automatically when needed.

Helper script(s)
^^^^^^^^^^^^^^^^

`run-spoken-language-identification.sh <https://github.com/k2-fsa/sherpa-onnx/blob/master/rust-api-examples/run-spoken-language-identification.sh>`_

.. code-block:: bash

  ./run-spoken-language-identification.sh

Run it directly with Cargo
^^^^^^^^^^^^^^^^^^^^^^^^^

.. code-block:: bash

  cargo run --example spoken_language_identification -- --help

---

```text
3dspeaker_speech_campplus_sv_en_voxceleb_16k.onnx 29.6
3dspeaker_speech_campplus_sv_zh-cn_16k-common.onnx 28.3
3dspeaker_speech_campplus_sv_zh_en_16k-common_advanced.onnx 28.3
3dspeaker_speech_eres2netv2_sv_zh-cn_16k-common.onnx 71.4
3dspeaker_speech_eres2net_base_200k_sv_zh-cn_16k-common.onnx 39.6
3dspeaker_speech_eres2net_base_sv_zh-cn_3dspeaker_16k.onnx 39.6
3dspeaker_speech_eres2net_large_sv_zh-cn_3dspeaker_16k.onnx 116.1
3dspeaker_speech_eres2net_sv_en_voxceleb_16k.onnx 26.5
3dspeaker_speech_eres2net_sv_zh-cn_16k-common.onnx 220.6
checksum.txt 0.0
fangjun-sr-1.wav 0.1
fangjun-sr-2.wav 0.2
fangjun-sr-3.wav 0.1
fangjun-test-sr-1.wav 0.2
fangjun-test-sr-2.wav 0.1
leijun-sr-1.wav 0.1
leijun-sr-2.wav 0.2
leijun-test-sr-1.wav 0.3
leijun-test-sr-2.wav 0.2
leijun-test-sr-3.wav 0.1
liudehua-sr-1.wav 0.1
liudehua-sr-2.wav 0.1
liudehua-test-sr-1.wav 0.1
liudehua-test-sr-2.wav 0.1
nemo_en_speakerverification_speakernet.onnx 23.4
nemo_en_titanet_large.onnx 101.4
nemo_en_titanet_small.onnx 40.3
wespeaker_en_voxceleb_CAM++.onnx 29.3
wespeaker_en_voxceleb_CAM++_LM.onnx 29.3
wespeaker_en_voxceleb_resnet152_LM.onnx 79.2
wespeaker_en_voxceleb_resnet221_LM.onnx 95.0
wespeaker_en_voxceleb_resnet293_LM.onnx 114.3
wespeaker_en_voxceleb_resnet34.onnx 26.5
wespeaker_en_voxceleb_resnet34_LM.onnx 26.5
wespeaker_zh_cnceleb_resnet34.onnx 26.5
wespeaker_zh_cnceleb_resnet34_LM.onnx 26.5
```
