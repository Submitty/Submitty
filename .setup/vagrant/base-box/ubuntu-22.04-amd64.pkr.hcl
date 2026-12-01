packer {
  required_plugins {
    virtualbox = {
      version = ">= 1.1.0"
      source  = "github.com/hashicorp/virtualbox"
    }
    vagrant = {
      version = ">= 1.1.0"
      source  = "github.com/hashicorp/vagrant"
    }
  }
}

# amd64 build for VirtualBox on an Intel/AMD host.

variable "output_box" {
  type    = string
  default = "output/ubuntu-22.04-amd64-virtualbox.box"
}

variable "cpus" {
  type    = number
  default = 2
}

variable "memory" {
  type    = number
  default = 4096
}

# In MB. The disk is dynamically allocated, so this is only the maximum size.
variable "disk_size" {
  type    = number
  default = 65536
}

# How long to wait after power-on before typing the boot command. Keystrokes sent before GRUB is
# ready are lost and the installer starts without autoinstall, so slow hosts (CI) need longer.
# Keep it under GRUB's 30 second menu timeout.
variable "boot_wait" {
  type    = string
  default = "15s"
}

# How long the OS install may take before Packer gives up. Hosts without hardware virtualization
# (VirtualBox "turtle mode", e.g. GitHub's macOS Intel runners) are many times slower.
variable "ssh_timeout" {
  type    = string
  default = "60m"
}

variable "headless" {
  type    = bool
  default = true
}

source "virtualbox-iso" "ubuntu" {
  vm_name       = "ubuntu-22.04-amd64-base"
  guest_os_type = "Ubuntu_64"
  iso_url       = "https://releases.ubuntu.com/22.04/ubuntu-22.04.5-live-server-amd64.iso"
  iso_checksum  = "file:https://releases.ubuntu.com/22.04/SHA256SUMS"

  cpus      = var.cpus
  memory    = var.memory
  disk_size = var.disk_size
  headless  = var.headless

  chipset        = "piix3"
  firmware       = "bios"
  gfx_controller = "vmsvga"
  gfx_vram_size  = 16
  nic_type       = "82540EM"
  usb            = false
  keyboard       = "ps2"
  mouse          = "ps2"

  hard_drive_interface     = "sata"
  iso_interface            = "sata"
  hard_drive_discard       = true
  hard_drive_nonrotational = true

  # Serves http/user-data and http/meta-data to the installer.
  http_directory = "${path.root}/http"

  # Edit the default GRUB entry to add autoinstall to the kernel line, then boot it with F10.
  # Editing the entry (rather than typing linux/initrd/boot at the GRUB console) lets GRUB load
  # the kernel and initrd itself, so nothing typed can be lost while a slow VM is busy loading.
  boot_wait = var.boot_wait
  boot_command = [
    "e<wait>",
    "<down><down><down><end>",
    " autoinstall ds=\"nocloud-net;s=http://{{ .HTTPIP }}:{{ .HTTPPort }}/\"",
    "<f10>",
  ]

  ssh_username = "vagrant"
  ssh_password = "vagrant"
  ssh_timeout  = var.ssh_timeout
  # The installer's own SSH server is up during install and rejects us; keep retrying until the real system boots.
  ssh_handshake_attempts = 500

  shutdown_command = "echo 'vagrant' | sudo -S shutdown -P now"

  guest_additions_mode = "upload"
  guest_additions_path = "VBoxGuestAdditions.iso"

  vboxmanage = [
    ["modifyvm", "{{ .Name }}", "--rtcuseutc", "on"],
    ["modifyvm", "{{ .Name }}", "--audio-enabled", "off"],
  ]
}

build {
  sources = ["source.virtualbox-iso.ubuntu"]

  provisioner "shell" {
    execute_command   = "echo 'vagrant' | {{ .Vars }} sudo -S -E bash -eu '{{ .Path }}'"
    script            = "${path.root}/scripts/update.sh"
    expect_disconnect = true
  }

  provisioner "shell" {
    execute_command = "echo 'vagrant' | {{ .Vars }} sudo -S -E bash -eu '{{ .Path }}'"
    pause_before    = "30s"
    scripts = [
      "${path.root}/scripts/vagrant.sh",
      "${path.root}/scripts/guest-additions.sh",
      "${path.root}/scripts/cleanup.sh",
    ]
  }

  post-processor "vagrant" {
    output            = var.output_box
    compression_level = 6
  }
}
